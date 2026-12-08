<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Pure-PHP MCP Streamable HTTP client (JSON-RPC 2.0 over HTTP POST).
 * Supports both `application/json` and `text/event-stream` responses as well
 * as `Mcp-Session-Id` session tracking and Bearer authentication.
 */
final class McpClient
{
    private ?string $sessionId = null;
    private int $nextId = 1;

    /** @var array<string, mixed>|null */
    private ?array $serverInfo = null;

    public function __construct(
        private readonly string $url,
        private readonly string $bearerToken = '',
        private readonly bool $verifySsl = true,
        private readonly int $timeout = 30,
    ) {
    }

    public static function fromSettings(?array $override = null): self
    {
        $cfg = $override ?? SettingsStore::all();

        return new self(
            url: self::normalizeUrl((string) ($cfg['mcp_url'] ?? '')),
            bearerToken: trim((string) ($cfg['mcp_bearer_token'] ?? '')),
            verifySsl: (bool) ($cfg['mcp_verify_ssl'] ?? true),
            timeout: max(5, min(120, (int) ($cfg['mcp_timeout'] ?? 30))),
        );
    }

    public static function normalizeUrl(string $url): string
    {
        $clean = rtrim(trim($url), '/');
        if ($clean === '') {
            return '';
        }
        // If user entered http://host:8220 without /mcp, keep it if it has a path,
        // otherwise append /mcp for FastMCP Streamable HTTP servers.
        $parsed = parse_url($clean);
        if (is_array($parsed) && empty($parsed['path'])) {
            return $clean.'/mcp';
        }

        return $clean;
    }

    /**
     * @return array<string, mixed>
     */
    public function initialize(): array
    {
        if ($this->sessionId !== null && $this->serverInfo !== null) {
            return $this->serverInfo;
        }

        $res = $this->rpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => new \stdClass(),
            'clientInfo' => [
                'name' => 'librenms-ai',
                'version' => '0.1.0',
            ],
        ]);

        // Best-effort initialized notification
        try {
            $this->notify('notifications/initialized');
        } catch (\Throwable) {
            // Non-fatal if server ignores notification
        }

        $this->serverInfo = is_array($res['serverInfo'] ?? null) ? $res['serverInfo'] : [];

        return $this->serverInfo;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        $this->initialize();
        $res = $this->rpc('tools/list', new \stdClass());
        $tools = $res['tools'] ?? [];

        return is_array($tools) ? array_values($tools) : [];
    }

    /**
     * Calls an MCP tool and returns normalized text + any inline base64 images.
     *
     * @param array<string, mixed> $arguments
     * @return array{text: string, images: array<int, array{mimeType: string, data: string}>, isError: bool, truncated: bool}
     */
    public function callTool(string $name, array $arguments = [], int $maxChars = 14000): array
    {
        $this->initialize();
        $argsPayload = $arguments === [] ? new \stdClass() : $arguments;
        $res = $this->rpc('tools/call', [
            'name' => $name,
            'arguments' => $argsPayload,
        ]);

        $contentItems = is_array($res['content'] ?? null) ? $res['content'] : [];
        $textParts = [];
        $images = [];

        foreach ($contentItems as $item) {
            if (! is_array($item)) {
                continue;
            }
            $type = (string) ($item['type'] ?? '');
            if ($type === 'text' && isset($item['text'])) {
                $textParts[] = (string) $item['text'];
            } elseif ($type === 'image' && ! empty($item['data'])) {
                $mime = (string) ($item['mimeType'] ?? 'image/png');
                $images[] = [
                    'mimeType' => $mime,
                    'data' => (string) $item['data'],
                ];
                $textParts[] = '[Image returned by tool: '.$mime.']';
            } elseif ($type === 'resource' && is_array($item['resource'] ?? null)) {
                $resText = (string) ($item['resource']['text'] ?? '');
                if ($resText !== '') {
                    $textParts[] = $resText;
                }
            }
        }

        if ($textParts === [] && isset($res['structuredContent'])) {
            $encoded = json_encode($res['structuredContent'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if (is_string($encoded)) {
                $textParts[] = $encoded;
            }
        }

        $text = implode("\n", $textParts);
        $truncated = false;
        if ($maxChars > 0 && strlen($text) > $maxChars) {
            $text = substr($text, 0, $maxChars)."\n\n[Output truncated at {$maxChars} characters to stay within context limits]";
            $truncated = true;
        }

        $result = [
            'text' => $text !== '' ? $text : '(empty tool response)',
            'images' => $images,
            'isError' => ! empty($res['isError']),
            'truncated' => $truncated,
        ];

        // Even on HTTP 200, inspect MCP payload for embedded authorization failures (UNAUTHORIZED / FORBIDDEN)
        $embeddedAuthErr = ToolExecutionException::inspectToolResult($result);
        if ($embeddedAuthErr !== null && $embeddedAuthErr->isAuthorizationError()) {
            throw $embeddedAuthErr;
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function testConnection(): array
    {
        $info = $this->initialize();
        $tools = $this->listTools();
        $names = array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $tools);

        $oxidizedTools = array_values(array_filter(
            $names,
            static fn (string $n): bool => str_contains(strtolower($n), 'oxidized')
        ));
        $alertTools = array_values(array_filter(
            $names,
            static fn (string $n): bool => str_contains(strtolower($n), 'alert')
        ));

        return [
            'ok' => true,
            'server_name' => (string) ($info['name'] ?? 'MCP Server'),
            'server_version' => (string) ($info['version'] ?? 'unknown'),
            'tool_count' => count($tools),
            'oxidized_tools' => $oxidizedTools,
            'alert_tools' => $alertTools,
        ];
    }

    /**
     * Parses either `text/event-stream` or `application/json` MCP response body.
     *
     * @return array<string, mixed>
     */
    public static function parseRpcBody(string $contentType, string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [];
        }

        if (stripos($contentType, 'text/event-stream') !== false || str_starts_with($trimmed, 'event:') || str_starts_with($trimmed, 'data:')) {
            $lastPayload = [];
            foreach (preg_split('/\r?\n/', $body) ?: [] as $line) {
                $line = trim($line);
                if (! str_starts_with($line, 'data:')) {
                    continue;
                }
                $jsonStr = trim(substr($line, 5));
                if ($jsonStr === '' || $jsonStr === '[DONE]') {
                    continue;
                }
                $decoded = json_decode($jsonStr, true);
                if (is_array($decoded)) {
                    $lastPayload = $decoded;
                }
            }

            return $lastPayload;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed>|\stdClass $params
     * @return array<string, mixed>
     */
    private function rpc(string $method, array|\stdClass $params): array
    {
        $payload = [
            'jsonrpc' => '2.0',
            'id' => $this->nextId++,
            'method' => $method,
            'params' => $params,
        ];

        $resp = $this->httpPost($payload);
        $decoded = self::parseRpcBody($resp['content_type'], $resp['body']);

        if (isset($decoded['error'])) {
            $errObj = is_array($decoded['error'])
                ? $decoded['error']
                : ['message' => (string) $decoded['error']];
            throw ToolExecutionException::fromMcpError($errObj, $method);
        }

        $result = $decoded['result'] ?? null;
        if (! is_array($result)) {
            throw new RuntimeException('Unexpected MCP response for '.$method.' (HTTP '.$resp['status'].')');
        }

        return $result;
    }

    private function notify(string $method): void
    {
        $this->httpPost([
            'jsonrpc' => '2.0',
            'method' => $method,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, content_type: string, body: string}
     */
    private function httpPost(array $payload): array
    {
        if ($this->url === '') {
            throw new RuntimeException('MCP Server URL is not configured.');
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json, text/event-stream',
        ];
        if ($this->bearerToken !== '') {
            $headers[] = 'Authorization: Bearer '.$this->bearerToken;
        }
        if ($this->sessionId !== null) {
            $headers[] = 'Mcp-Session-Id: '.$this->sessionId;
        }

        $respHeaders = [];
        $ch = curl_init($this->url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $bodyJson = json_encode($payload, JSON_UNESCAPED_SLASHES);
        if ($bodyJson === false) {
            throw new RuntimeException('Failed to encode MCP JSON-RPC payload.');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $bodyJson,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                $len = strlen($headerLine);
                $parts = explode(':', $headerLine, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }

                return $len;
            },
        ]);

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw ToolExecutionException::timeout('MCP request timed out: '.$error);
            }
            throw ToolExecutionException::toolUnavailable('MCP connection failed: '.$error);
        }

        if (! empty($respHeaders['mcp-session-id'])) {
            $this->sessionId = $respHeaders['mcp-session-id'];
        }

        if ($status >= 400) {
            $snippet = substr(trim((string) $raw), 0, 300);
            throw ToolExecutionException::fromHttpStatus($status, "MCP server returned HTTP {$status}: {$snippet}");
        }

        return [
            'status' => $status,
            'content_type' => (string) ($respHeaders['content-type'] ?? 'application/json'),
            'body' => (string) $raw,
        ];
    }
}
