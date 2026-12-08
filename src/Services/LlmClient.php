<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Multi-provider LLM client with native tool/function calling support:
 * - openai_compatible (OpenAI, Ollama, vLLM, LiteLLM, OpenRouter, Groq, etc.)
 * - anthropic (Claude Messages API)
 * - gemini (Google Gemini generateContent API)
 */
final class LlmClient
{
    public function __construct(
        private readonly string $provider,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $model,
        private readonly bool $verifySsl = true,
        private readonly int $timeout = 90,
        private readonly float $temperature = 0.2,
        private readonly int $maxTokens = 8192,
        private readonly string $proxyUrl = '',
    ) {
    }

    public static function fromSettings(?array $override = null): self
    {
        $cfg = $override ?? SettingsStore::all();
        $proxy = (! empty($cfg['web_proxy_for_llm']) && ! empty($cfg['web_proxy_url']))
            ? trim((string) $cfg['web_proxy_url'])
            : '';

        $baseUrl = rtrim(trim((string) ($cfg['llm_base_url'] ?? 'https://api.openai.com/v1')), '/');
        if (! empty($cfg['enforce_local_llm_only'])) {
            $chk = SecurityGuardService::validateLocalLlmEndpoint($baseUrl);
            if (! $chk['ok']) {
                throw new RuntimeException($chk['reason']);
            }
        }

        return new self(
            provider: SettingsStore::normalizeProvider((string) ($cfg['llm_provider'] ?? SettingsStore::PROVIDER_OPENAI_COMPAT)),
            baseUrl: $baseUrl,
            apiKey: trim((string) ($cfg['llm_api_key'] ?? '')),
            model: trim((string) ($cfg['llm_model'] ?? '')),
            verifySsl: (bool) ($cfg['llm_verify_ssl'] ?? true),
            timeout: max(10, min(300, (int) ($cfg['llm_timeout'] ?? 90))),
            temperature: max(0.0, min(1.0, (float) ($cfg['llm_temperature'] ?? 0.2))),
            maxTokens: max(512, min(32768, (int) ($cfg['llm_max_tokens'] ?? 8192))),
            proxyUrl: $proxy,
        );
    }

    /**
     * Executes one LLM turn with normalized conversation messages and MCP tools.
     *
     * Normalized message format:
     * - ['role' => 'user'|'assistant', 'content' => string, 'tool_calls' => [...]]
     * - ['role' => 'tool', 'tool_call_id' => string, 'name' => string, 'content' => string]
     *
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $mcpTools
     * @return array{
     *   content: string,
     *   tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>,
     *   usage: array<string, int>
     * }
     */
    public function chat(string $systemPrompt, array $messages, array $mcpTools = []): array
    {
        if ($this->model === '') {
            throw new RuntimeException('LLM model is not configured.');
        }

        return match ($this->provider) {
            SettingsStore::PROVIDER_ANTHROPIC => $this->chatAnthropic($systemPrompt, $messages, $mcpTools),
            SettingsStore::PROVIDER_GEMINI => $this->chatGemini($systemPrompt, $messages, $mcpTools),
            default => $this->chatOpenAiCompatible($systemPrompt, $messages, $mcpTools),
        };
    }

    /**
     * Fetches available model IDs from the configured provider (best effort).
     *
     * @return array<int, string>
     */
    public function listModels(): array
    {
        if ($this->provider === SettingsStore::PROVIDER_ANTHROPIC) {
            return [
                'claude-sonnet-4-20250514',
                'claude-3-7-sonnet-latest',
                'claude-3-5-haiku-latest',
            ];
        }

        if ($this->provider === SettingsStore::PROVIDER_GEMINI) {
            $base = $this->baseUrl !== '' ? $this->baseUrl : 'https://generativelanguage.googleapis.com/v1beta';
            if ($this->apiKey === '') {
                return ['gemini-2.5-flash', 'gemini-2.5-pro', 'gemini-2.0-flash'];
            }
            $url = $base.'/models?key='.urlencode($this->apiKey);
            $data = $this->httpJson('GET', $url, []);
            $models = [];
            foreach (($data['models'] ?? []) as $m) {
                if (! is_array($m)) {
                    continue;
                }
                $methods = is_array($m['supportedGenerationMethods'] ?? null) ? $m['supportedGenerationMethods'] : [];
                if ($methods !== [] && ! in_array('generateContent', $methods, true)) {
                    continue;
                }
                $name = preg_replace('#^models/#', '', (string) ($m['name'] ?? ''));
                if ($name !== '') {
                    $models[] = $name;
                }
            }
            sort($models);

            return $models;
        }

        // OpenAI-compatible (OpenAI, Ollama /v1/models, vLLM, LiteLLM, OpenRouter)
        $base = $this->baseUrl !== '' ? $this->baseUrl : 'https://api.openai.com/v1';
        $headers = [];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiKey;
        }
        $data = $this->httpJson('GET', $base.'/models', $headers);
        $models = [];
        foreach (($data['data'] ?? []) as $m) {
            if (is_array($m) && ! empty($m['id'])) {
                $models[] = (string) $m['id'];
            }
        }
        sort($models);

        return $models;
    }

    /**
     * Quick connectivity test with a tiny non-tool prompt.
     *
     * @return array{ok: bool, model: string, provider: string, reply: string}
     */
    public function testConnection(): array
    {
        $res = $this->chat(
            'Reply with exactly: OK',
            [['role' => 'user', 'content' => 'Ping']],
            []
        );

        return [
            'ok' => true,
            'provider' => $this->provider,
            'model' => $this->model,
            'reply' => trim($res['content']),
        ];
    }

    /**
     * Sanitizes a JSON schema from MCP so OpenAI, Anthropic, and Gemini accept it cleanly.
     *
     * @param mixed $schema
     * @return array<string, mixed>
     */
    public static function sanitizeSchema(mixed $schema, bool $strictGemini = false): array
    {
        if (! is_array($schema)) {
            return ['type' => 'object', 'properties' => new \stdClass()];
        }

        $clean = self::sanitizeSchemaNode($schema, $strictGemini);
        if (! isset($clean['type'])) {
            $clean['type'] = 'object';
        }
        if ($clean['type'] === 'object') {
            if (! isset($clean['properties']) || ! is_array($clean['properties']) || $clean['properties'] === []) {
                $clean['properties'] = new \stdClass();
            }
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function sanitizeSchemaNode(array $node, bool $strictGemini): array
    {
        $drop = ['$schema', '$id', 'title', 'examples', 'default'];
        if ($strictGemini) {
            $drop[] = 'additionalProperties';
            $drop[] = 'exclusiveMinimum';
            $drop[] = 'exclusiveMaximum';
        }

        $out = [];
        foreach ($node as $k => $v) {
            if (in_array((string) $k, $drop, true)) {
                continue;
            }
            if ($k === 'anyOf' || $k === 'oneOf') {
                // Pick the first non-null branch for broad provider compatibility
                if (is_array($v)) {
                    foreach ($v as $branch) {
                        if (is_array($branch) && ($branch['type'] ?? null) !== 'null') {
                            $merged = self::sanitizeSchemaNode($branch, $strictGemini);
                            foreach ($merged as $mk => $mv) {
                                $out[$mk] = $mv;
                            }
                            break;
                        }
                    }
                }
                continue;
            }
            if ($k === 'type' && is_array($v)) {
                $nonNull = array_values(array_filter($v, static fn ($t): bool => $t !== 'null'));
                $out['type'] = (string) ($nonNull[0] ?? 'string');
                continue;
            }
            if ($k === 'properties' && is_array($v)) {
                $props = [];
                foreach ($v as $propName => $propSchema) {
                    if (is_array($propSchema)) {
                        $props[$propName] = self::sanitizeSchemaNode($propSchema, $strictGemini);
                    }
                }
                $out['properties'] = $props === [] ? new \stdClass() : $props;
                continue;
            }
            if ($k === 'items' && is_array($v)) {
                $out['items'] = self::sanitizeSchemaNode($v, $strictGemini);
                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $mcpTools
     * @return array{content: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, usage: array<string, int>}
     */
    private function chatOpenAiCompatible(string $systemPrompt, array $messages, array $mcpTools): array
    {
        $apiMessages = [];
        if ($systemPrompt !== '') {
            $apiMessages[] = ['role' => 'system', 'content' => $systemPrompt];
        }

        foreach ($messages as $m) {
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'tool') {
                $apiMessages[] = [
                    'role' => 'tool',
                    'tool_call_id' => (string) ($m['tool_call_id'] ?? ''),
                    'content' => (string) ($m['content'] ?? ''),
                ];
            } elseif ($role === 'assistant' && ! empty($m['tool_calls'])) {
                $tcs = [];
                foreach ($m['tool_calls'] as $tc) {
                    $args = $tc['arguments'] ?? [];
                    $tcs[] = [
                        'id' => (string) ($tc['id'] ?? ''),
                        'type' => 'function',
                        'function' => [
                            'name' => (string) ($tc['name'] ?? ''),
                            'arguments' => json_encode($args === [] ? new \stdClass() : $args, JSON_UNESCAPED_SLASHES),
                        ],
                    ];
                }
                $apiMessages[] = [
                    'role' => 'assistant',
                    'content' => ($m['content'] ?? '') !== '' ? (string) $m['content'] : null,
                    'tool_calls' => $tcs,
                ];
            } else {
                $apiMessages[] = [
                    'role' => $role,
                    'content' => (string) ($m['content'] ?? ''),
                ];
            }
        }

        $payload = [
            'model' => $this->model,
            'messages' => $apiMessages,
            'temperature' => $this->temperature,
            'max_tokens' => $this->maxTokens,
        ];

        if ($mcpTools !== []) {
            $tools = [];
            foreach ($mcpTools as $t) {
                $tools[] = [
                    'type' => 'function',
                    'function' => [
                        'name' => (string) ($t['name'] ?? ''),
                        'description' => substr((string) ($t['description'] ?? ''), 0, 1024),
                        'parameters' => self::sanitizeSchema($t['inputSchema'] ?? null, false),
                    ],
                ];
            }
            $payload['tools'] = $tools;
            $payload['tool_choice'] = 'auto';
        }

        $headers = ['Content-Type: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiKey;
        }

        $base = $this->baseUrl !== '' ? $this->baseUrl : 'https://api.openai.com/v1';
        $data = $this->httpJson('POST', $base.'/chat/completions', $headers, $payload);

        $choice = $data['choices'][0]['message'] ?? null;
        if (! is_array($choice)) {
            throw new RuntimeException('Unexpected OpenAI-compatible response: missing choices[0].message');
        }

        $toolCalls = [];
        foreach (($choice['tool_calls'] ?? []) as $tc) {
            if (! is_array($tc) || empty($tc['function']['name'])) {
                continue;
            }
            $rawArgs = $tc['function']['arguments'] ?? '{}';
            $parsedArgs = is_string($rawArgs) ? json_decode($rawArgs, true) : $rawArgs;
            $toolCalls[] = [
                'id' => (string) ($tc['id'] ?? ('call_'.bin2hex(random_bytes(4)))),
                'name' => (string) $tc['function']['name'],
                'arguments' => is_array($parsedArgs) ? $parsedArgs : [],
            ];
        }

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $finishReason = strtolower((string) ($data['choices'][0]['finish_reason'] ?? ''));

        return [
            'content' => (string) ($choice['content'] ?? ''),
            'tool_calls' => $toolCalls,
            'truncated' => in_array($finishReason, ['length', 'max_tokens'], true),
            'usage' => [
                'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $mcpTools
     * @return array{content: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, usage: array<string, int>}
     */
    private function chatAnthropic(string $systemPrompt, array $messages, array $mcpTools): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Anthropic API key is required.');
        }

        $apiMessages = [];
        foreach ($messages as $m) {
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'tool') {
                $block = [
                    'type' => 'tool_result',
                    'tool_use_id' => (string) ($m['tool_call_id'] ?? ''),
                    'content' => (string) ($m['content'] ?? ''),
                ];
                // Merge consecutive tool results into a single user message as Anthropic requires
                $lastIdx = count($apiMessages) - 1;
                if ($lastIdx >= 0 && $apiMessages[$lastIdx]['role'] === 'user' && is_array($apiMessages[$lastIdx]['content'])) {
                    $apiMessages[$lastIdx]['content'][] = $block;
                } else {
                    $apiMessages[] = ['role' => 'user', 'content' => [$block]];
                }
            } elseif ($role === 'assistant' && ! empty($m['tool_calls'])) {
                $blocks = [];
                if (($m['content'] ?? '') !== '') {
                    $blocks[] = ['type' => 'text', 'text' => (string) $m['content']];
                }
                foreach ($m['tool_calls'] as $tc) {
                    $args = $tc['arguments'] ?? [];
                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => (string) ($tc['id'] ?? ''),
                        'name' => (string) ($tc['name'] ?? ''),
                        'input' => $args === [] ? new \stdClass() : $args,
                    ];
                }
                $apiMessages[] = ['role' => 'assistant', 'content' => $blocks];
            } else {
                $apiMessages[] = [
                    'role' => $role === 'assistant' ? 'assistant' : 'user',
                    'content' => (string) ($m['content'] ?? ''),
                ];
            }
        }

        $payload = [
            'model' => $this->model,
            'max_tokens' => $this->maxTokens,
            'temperature' => $this->temperature,
            'messages' => $apiMessages,
        ];
        if ($systemPrompt !== '') {
            $payload['system'] = $systemPrompt;
        }
        if ($mcpTools !== []) {
            $tools = [];
            foreach ($mcpTools as $t) {
                $tools[] = [
                    'name' => (string) ($t['name'] ?? ''),
                    'description' => substr((string) ($t['description'] ?? ''), 0, 1024),
                    'input_schema' => self::sanitizeSchema($t['inputSchema'] ?? null, false),
                ];
            }
            $payload['tools'] = $tools;
        }

        $headers = [
            'Content-Type: application/json',
            'x-api-key: '.$this->apiKey,
            'anthropic-version: 2023-06-01',
        ];
        $base = $this->baseUrl !== '' ? $this->baseUrl : 'https://api.anthropic.com';
        $endpoint = str_ends_with($base, '/v1') ? $base.'/messages' : $base.'/v1/messages';

        $data = $this->httpJson('POST', $endpoint, $headers, $payload);

        $textParts = [];
        $toolCalls = [];
        foreach (($data['content'] ?? []) as $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? '') === 'text') {
                $textParts[] = (string) ($block['text'] ?? '');
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = [
                    'id' => (string) ($block['id'] ?? ('toolu_'.bin2hex(random_bytes(4)))),
                    'name' => (string) ($block['name'] ?? ''),
                    'arguments' => is_array($block['input'] ?? null) ? $block['input'] : [],
                ];
            }
        }

        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $stopReason = strtolower((string) ($data['stop_reason'] ?? ''));

        return [
            'content' => implode("\n", $textParts),
            'tool_calls' => $toolCalls,
            'truncated' => $stopReason === 'max_tokens',
            'usage' => [
                'prompt_tokens' => (int) ($usage['input_tokens'] ?? 0),
                'completion_tokens' => (int) ($usage['output_tokens'] ?? 0),
            ],
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @param array<int, array<string, mixed>> $mcpTools
     * @return array{content: string, tool_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>, usage: array<string, int>}
     */
    private function chatGemini(string $systemPrompt, array $messages, array $mcpTools): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Gemini API key is required.');
        }

        $contents = [];
        foreach ($messages as $m) {
            $role = (string) ($m['role'] ?? 'user');
            if ($role === 'tool') {
                $part = [
                    'functionResponse' => [
                        'name' => (string) ($m['name'] ?? 'tool'),
                        'response' => ['result' => (string) ($m['content'] ?? '')],
                    ],
                ];
                $lastIdx = count($contents) - 1;
                if ($lastIdx >= 0 && $contents[$lastIdx]['role'] === 'user' && isset($contents[$lastIdx]['parts'][0]['functionResponse'])) {
                    $contents[$lastIdx]['parts'][] = $part;
                } else {
                    $contents[] = ['role' => 'user', 'parts' => [$part]];
                }
            } elseif ($role === 'assistant' && ! empty($m['tool_calls'])) {
                $parts = [];
                if (($m['content'] ?? '') !== '') {
                    $parts[] = ['text' => (string) $m['content']];
                }
                foreach ($m['tool_calls'] as $tc) {
                    $args = $tc['arguments'] ?? [];
                    $parts[] = [
                        'functionCall' => [
                            'name' => (string) ($tc['name'] ?? ''),
                            'args' => $args === [] ? new \stdClass() : $args,
                        ],
                    ];
                }
                $contents[] = ['role' => 'model', 'parts' => $parts];
            } else {
                $contents[] = [
                    'role' => $role === 'assistant' ? 'model' : 'user',
                    'parts' => [['text' => (string) ($m['content'] ?? '')]],
                ];
            }
        }

        $payload = [
            'contents' => $contents,
            'generationConfig' => [
                'temperature' => $this->temperature,
                'maxOutputTokens' => $this->maxTokens,
            ],
        ];
        if ($systemPrompt !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $systemPrompt]]];
        }
        if ($mcpTools !== []) {
            $decls = [];
            foreach ($mcpTools as $t) {
                $decls[] = [
                    'name' => (string) ($t['name'] ?? ''),
                    'description' => substr((string) ($t['description'] ?? ''), 0, 1024),
                    'parameters' => self::sanitizeSchema($t['inputSchema'] ?? null, true),
                ];
            }
            $payload['tools'] = [['functionDeclarations' => $decls]];
        }

        $base = $this->baseUrl !== '' ? $this->baseUrl : 'https://generativelanguage.googleapis.com/v1beta';
        $url = $base.'/models/'.rawurlencode($this->model).':generateContent?key='.urlencode($this->apiKey);

        $data = $this->httpJson('POST', $url, ['Content-Type: application/json'], $payload);

        $parts = $data['candidates'][0]['content']['parts'] ?? [];
        $textParts = [];
        $toolCalls = [];
        foreach ((is_array($parts) ? $parts : []) as $part) {
            if (! is_array($part)) {
                continue;
            }
            if (isset($part['text'])) {
                $textParts[] = (string) $part['text'];
            }
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $toolCalls[] = [
                    'id' => 'gemini_'.bin2hex(random_bytes(4)),
                    'name' => (string) ($part['functionCall']['name'] ?? ''),
                    'arguments' => is_array($part['functionCall']['args'] ?? null) ? $part['functionCall']['args'] : [],
                ];
            }
        }

        $usage = is_array($data['usageMetadata'] ?? null) ? $data['usageMetadata'] : [];
        $finishReason = strtoupper((string) ($data['candidates'][0]['finishReason'] ?? ''));

        return [
            'content' => implode("\n", $textParts),
            'tool_calls' => $toolCalls,
            'truncated' => $finishReason === 'MAX_TOKENS',
            'usage' => [
                'prompt_tokens' => (int) ($usage['promptTokenCount'] ?? 0),
                'completion_tokens' => (int) ($usage['candidatesTokenCount'] ?? 0),
            ],
        ];
    }

    /**
     * @param array<int, string> $headers
     * @param array<string, mixed>|null $payload
     * @return array<string, mixed>
     */
    private function httpJson(string $method, string $url, array $headers, ?array $payload = null): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL.');
        }

        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(15, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
        ];

        if ($payload !== null) {
            $json = json_encode($payload, JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                throw new RuntimeException('Failed to encode LLM JSON payload.');
            }
            $opts[CURLOPT_POSTFIELDS] = $json;
        }
        if ($this->proxyUrl !== '') {
            $opts[CURLOPT_PROXY] = $this->proxyUrl;
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $raw === false) {
            throw new RuntimeException('LLM request failed: '.$error);
        }

        $decoded = json_decode((string) $raw, true);
        if ($status >= 400) {
            $errMsg = '';
            if (is_array($decoded)) {
                $errMsg = (string) ($decoded['error']['message'] ?? $decoded['message'] ?? json_encode($decoded['error'] ?? $decoded));
            } else {
                $errMsg = substr(trim((string) $raw), 0, 300);
            }
            throw new RuntimeException("LLM API error (HTTP {$status}): {$errMsg}");
        }

        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON returned by LLM API.');
        }

        return $decoded;
    }
}
