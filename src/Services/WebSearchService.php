<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Opt-in Web Search service for looking up CVEs, vendor security advisories,
 * firmware bugs, SNMP OIDs, and KB articles. Supports DuckDuckGo (no API key),
 * self-hosted SearXNG, Brave Search, and Tavily — with optional HTTP/SOCKS5 proxy.
 */
final class WebSearchService
{
    public const PROVIDER_DUCKDUCKGO = 'duckduckgo';
    public const PROVIDER_SEARXNG = 'searxng';
    public const PROVIDER_BRAVE = 'brave';
    public const PROVIDER_TAVILY = 'tavily';

    public function __construct(
        private readonly string $provider = self::PROVIDER_DUCKDUCKGO,
        private readonly string $apiKey = '',
        private readonly string $searxngUrl = '',
        private readonly string $proxyUrl = '',
        private readonly bool $verifySsl = true,
        private readonly int $timeout = 15,
    ) {
    }

    public static function fromSettings(?array $cfg = null): self
    {
        $c = $cfg ?? SettingsStore::all();

        return new self(
            provider: self::normalizeProvider((string) ($c['web_search_provider'] ?? self::PROVIDER_DUCKDUCKGO)),
            apiKey: (string) ($c['web_search_api_key'] ?? ''),
            searxngUrl: rtrim(trim((string) ($c['web_search_searxng_url'] ?? '')), '/'),
            proxyUrl: trim((string) ($c['web_proxy_url'] ?? '')),
            verifySsl: (bool) ($c['llm_verify_ssl'] ?? true),
            timeout: 15,
        );
    }

    public static function normalizeProvider(string $provider): string
    {
        $p = strtolower(trim($provider));

        return in_array($p, [self::PROVIDER_DUCKDUCKGO, self::PROVIDER_SEARXNG, self::PROVIDER_BRAVE, self::PROVIDER_TAVILY], true)
            ? $p
            : self::PROVIDER_DUCKDUCKGO;
    }

    public static function handlesTool(string $toolName): bool
    {
        return $toolName === 'web_search';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        return [
            [
                'name' => 'web_search',
                'description' => 'Search the public web for CVEs, vendor security advisories, firmware bugs, SNMP OIDs, or switch/router documentation not present in local manuals.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Search query (e.g. "Alcatel OmniSwitch OS6860N CRAOS8X-58036" or "ArubaOS-CX LACP configuration").'],
                        'limit' => ['type' => 'integer', 'description' => 'Number of results to return (default 5, max 10).'],
                    ],
                    'required' => ['query'],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function callTool(string $toolName, array $args = [], int $maxChars = 14000): array
    {
        if ($toolName !== 'web_search') {
            throw new RuntimeException("Unsupported web search tool: {$toolName}");
        }

        $rawQuery = trim((string) ($args['query'] ?? ''));
        if ($rawQuery === '') {
            throw new RuntimeException('web_search requires a non-empty query.');
        }

        // Corporate DLP guard: strip private IPs, internal hostnames, MACs & secrets before external search
        $san = SecurityGuardService::sanitizeWebSearchQuery($rawQuery);
        if ($san['blocked']) {
            return [
                'text' => 'Blocked by Corporate Web Search Sanitization: query contained only internal IPs/hostnames/secrets and no safe public search terms.',
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }
        $query = $san['sanitized_query'];
        $limit = max(1, min(10, (int) ($args['limit'] ?? 5)));

        $results = match ($this->provider) {
            self::PROVIDER_SEARXNG => $this->searchSearxng($query, $limit),
            self::PROVIDER_BRAVE => $this->searchBrave($query, $limit),
            self::PROVIDER_TAVILY => $this->searchTavily($query, $limit),
            default => $this->searchDuckDuckGo($query, $limit),
        };

        $payload = json_encode([
            'provider' => $this->provider,
            'query' => $query,
            'count' => count($results),
            'results' => $results,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';

        $truncated = false;
        if (strlen($payload) > $maxChars) {
            $payload = substr($payload, 0, $maxChars)."\n...[truncated]";
            $truncated = true;
        }

        return [
            'text' => $payload,
            'images' => [],
            'isError' => false,
            'truncated' => $truncated,
        ];
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    private function searchDuckDuckGo(string $query, int $limit): array
    {
        $url = 'https://html.duckduckgo.com/html/?q='.rawurlencode($query);
        $html = $this->httpRequest('GET', $url, [
            'Accept: text/html',
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) LibreNMS-AI/1.6',
        ]);

        return self::parseDuckDuckGoHtml($html, $limit);
    }

    /**
     * Parses DuckDuckGo HTML search results cleanly without external DOM dependencies.
     *
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    public static function parseDuckDuckGoHtml(string $html, int $limit = 5): array
    {
        $results = [];
        if (preg_match_all('/<a[^>]+class="[^"]*result__a[^"]*"[^>]+href="([^"]+)"[^>]*>([\s\S]*?)<\/a>/i', $html, $links, PREG_SET_ORDER)) {
            preg_match_all('/<a[^>]+class="[^"]*result__snippet[^"]*"[^>]*>([\s\S]*?)<\/a>|<div[^>]+class="[^"]*result__snippet[^"]*"[^>]*>([\s\S]*?)<\/div>/i', $html, $snippets);
            $snipList = [];
            foreach ($snippets[0] ?? [] as $idx => $_) {
                $rawSnip = ($snippets[1][$idx] ?? '') !== '' ? $snippets[1][$idx] : ($snippets[2][$idx] ?? '');
                $snipList[] = trim(html_entity_decode(strip_tags($rawSnip), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }

            foreach ($links as $i => $m) {
                $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                // Unwrap DuckDuckGo redirect uddg=...
                if (preg_match('/[?&]uddg=([^&]+)/', $href, $um) === 1) {
                    $href = urldecode($um[1]);
                }
                $title = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
                if ($title === '' || $href === '') {
                    continue;
                }
                $results[] = [
                    'title' => $title,
                    'url' => $href,
                    'snippet' => $snipList[$i] ?? '',
                ];
                if (count($results) >= $limit) {
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    private function searchSearxng(string $query, int $limit): array
    {
        if ($this->searxngUrl === '') {
            throw new RuntimeException('SearXNG URL is not configured in AI Settings.');
        }

        // 1. Prefer SearXNG JSON API when enabled in settings.yml (search.formats: [html, json])
        $jsonUrl = $this->searxngUrl.'/search?q='.rawurlencode($query).'&format=json';
        try {
            $raw = $this->httpRequest('GET', $jsonUrl, [
                'Accept: application/json',
                'User-Agent: Mozilla/5.0 (X11; Linux x86_64) LibreNMS-AI/1.6',
            ]);
            $data = json_decode($raw, true);
            if (is_array($data) && isset($data['results']) && is_array($data['results'])) {
                $out = [];
                foreach ($data['results'] as $r) {
                    if (! is_array($r)) {
                        continue;
                    }
                    $out[] = [
                        'title' => (string) ($r['title'] ?? ''),
                        'url' => (string) ($r['url'] ?? ''),
                        'snippet' => (string) ($r['content'] ?? ''),
                    ];
                    if (count($out) >= $limit) {
                        break;
                    }
                }

                return $out;
            }
        } catch (RuntimeException $e) {
            // SearXNG disables format=json by default (returns HTTP 403) — fall back to HTML search
            if (! str_contains($e->getMessage(), 'HTTP 403')) {
                throw $e;
            }
        }

        // 2. Automatic fallback to standard SearXNG HTML search (works with default SearXNG config)
        $htmlUrl = $this->searxngUrl.'/search?q='.rawurlencode($query);
        $html = $this->httpRequest('GET', $htmlUrl, [
            'Accept: text/html',
            'User-Agent: Mozilla/5.0 (X11; Linux x86_64) LibreNMS-AI/1.6',
        ]);

        return self::parseSearxngHtml($html, $limit);
    }

    /**
     * Parses standard SearXNG HTML search results (<article class="result">).
     *
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    public static function parseSearxngHtml(string $html, int $limit = 5): array
    {
        $results = [];
        if (preg_match_all('/<article[^>]*class="[^"]*result[^"]*"[^>]*>([\s\S]*?)<\/article>/i', $html, $articles)) {
            foreach ($articles[1] as $block) {
                $href = '';
                $title = '';
                if (preg_match('/<h[34][^>]*>[\s\S]*?<a[^>]+href="([^"]+)"[^>]*>([\s\S]*?)<\/a>/i', $block, $hm) === 1) {
                    $href = html_entity_decode($hm[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $title = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($hm[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
                } elseif (preg_match('/<a[^>]+href="(https?:\/\/[^"]+)"[^>]*>([\s\S]*?)<\/a>/i', $block, $am) === 1) {
                    $href = html_entity_decode($am[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $title = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($am[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
                }
                if ($href === '' || $title === '') {
                    continue;
                }
                $snippet = '';
                if (preg_match('/<p[^>]*class="[^"]*content[^"]*"[^>]*>([\s\S]*?)<\/p>/i', $block, $sm) === 1) {
                    $snippet = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($sm[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '');
                }
                $results[] = [
                    'title' => $title,
                    'url' => $href,
                    'snippet' => $snippet,
                ];
                if (count($results) >= $limit) {
                    break;
                }
            }
        }

        return $results;
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    private function searchBrave(string $query, int $limit): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Brave Search API key is required.');
        }
        $url = 'https://api.search.brave.com/res/v1/web/search?q='.rawurlencode($query).'&count='.$limit;
        $raw = $this->httpRequest('GET', $url, [
            'Accept: application/json',
            'X-Subscription-Token: '.$this->apiKey,
        ]);
        $data = json_decode($raw, true);
        $out = [];
        foreach ((array) ($data['web']['results'] ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $out[] = [
                'title' => (string) ($r['title'] ?? ''),
                'url' => (string) ($r['url'] ?? ''),
                'snippet' => (string) ($r['description'] ?? ''),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @return array<int, array{title: string, url: string, snippet: string}>
     */
    private function searchTavily(string $query, int $limit): array
    {
        if ($this->apiKey === '') {
            throw new RuntimeException('Tavily API key is required.');
        }
        $body = json_encode([
            'api_key' => $this->apiKey,
            'query' => $query,
            'max_results' => $limit,
            'search_depth' => 'basic',
        ], JSON_UNESCAPED_SLASHES) ?: '{}';

        $raw = $this->httpRequest('POST', 'https://api.tavily.com/search', [
            'Content-Type: application/json',
            'Accept: application/json',
        ], $body);
        $data = json_decode($raw, true);
        $out = [];
        foreach ((array) ($data['results'] ?? []) as $r) {
            if (! is_array($r)) {
                continue;
            }
            $out[] = [
                'title' => (string) ($r['title'] ?? ''),
                'url' => (string) ($r['url'] ?? ''),
                'snippet' => (string) ($r['content'] ?? ''),
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<int, string> $headers
     */
    private function httpRequest(string $method, string $url, array $headers = [], ?string $body = null): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for web search.');
        }

        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 4,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
            CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
        ];
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        if ($this->proxyUrl !== '') {
            $opts[CURLOPT_PROXY] = $this->proxyUrl;
        }

        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $err !== '') {
            throw new RuntimeException('Web search request failed: '.$err);
        }
        if ($code >= 400) {
            throw new RuntimeException("Web search returned HTTP {$code}.");
        }

        return (string) $resp;
    }
}
