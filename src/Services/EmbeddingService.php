<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Local Embedding, Hybrid Reciprocal Rank Fusion (RRF), and Optional Reranking Service (v2.15.0).
 *
 * Works with local Ollama (`/api/embeddings` or `/v1/embeddings`, e.g. `nomic-embed-text`,
 * `mxbai-embed-large`, `bge-m3`), vLLM, or OpenAI-compatible embedding endpoints, with pure-PHP
 * cosine similarity, RRF hybrid fusion (FTS5/BM25 + semantic), and metadata-aware reranking.
 */
final class EmbeddingService
{
    public function __construct(
        private readonly string $baseUrl = '',
        private readonly string $model = '',
        private readonly string $apiKey = '',
        private readonly bool $verifySsl = true,
        private readonly int $timeout = 15,
    ) {
    }

    public static function fromSettings(?array $cfg = null): self
    {
        $c = $cfg ?? SettingsStore::all();

        return new self(
            baseUrl: rtrim(trim((string) ($c['embedding_base_url'] ?? '')), '/'),
            model: trim((string) ($c['embedding_model'] ?? '')),
            apiKey: (string) ($c['embedding_api_key'] ?? ($c['llm_api_key'] ?? '')),
            verifySsl: (bool) ($c['llm_verify_ssl'] ?? true),
            timeout: 15,
        );
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->model !== '';
    }

    /**
     * Generates a dense float vector for a single text string via local/remote embedding API.
     *
     * @return array<int, float>|null
     */
    public function embed(string $text): ?array
    {
        $clean = trim($text);
        if (! $this->isConfigured() || $clean === '' || ! function_exists('curl_init')) {
            return null;
        }
        $clean = mb_substr($clean, 0, 4000, 'UTF-8');

        $isOllamaNative = str_ends_with($this->baseUrl, '/api/embeddings');
        $url = $isOllamaNative
            ? $this->baseUrl
            : (str_ends_with($this->baseUrl, '/embeddings') ? $this->baseUrl : $this->baseUrl.'/embeddings');

        $payload = $isOllamaNative
            ? ['model' => $this->model, 'prompt' => $clean]
            : ['model' => $this->model, 'input' => $clean];

        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if ($this->apiKey !== '') {
            $headers[] = 'Authorization: Bearer '.$this->apiKey;
        }

        try {
            $ch = curl_init($url);
            if ($ch === false) {
                return null;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_SLASHES),
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_SSL_VERIFYPEER => $this->verifySsl,
                CURLOPT_SSL_VERIFYHOST => $this->verifySsl ? 2 : 0,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (! is_string($body) || $code < 200 || $code >= 300) {
                return null;
            }
            $data = json_decode($body, true);
            if (! is_array($data)) {
                return null;
            }
            $vec = $data['embedding'] ?? ($data['data'][0]['embedding'] ?? null);
            if (! is_array($vec) || $vec === []) {
                return null;
            }

            return array_map('floatval', $vec);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Pure-PHP cosine similarity between two embedding vectors (-1.0 to 1.0).
     *
     * @param array<int, float> $a
     * @param array<int, float> $b
     */
    public static function cosineSimilarity(array $a, array $b): float
    {
        $n = min(count($a), count($b));
        if ($n === 0) {
            return 0.0;
        }
        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dot += $a[$i] * $b[$i];
            $normA += $a[$i] * $a[$i];
            $normB += $b[$i] * $b[$i];
        }
        $denom = sqrt($normA) * sqrt($normB);

        return $denom > 1e-12 ? ($dot / $denom) : 0.0;
    }

    /**
     * Hybrid Reciprocal Rank Fusion (RRF) combining BM25 keyword results and semantic
     * vector results into a single deduplicated ranking.
     *
     * @param array<int, array<string, mixed>> $bm25Hits Ordered best-first
     * @param array<int, array<string, mixed>> $semanticHits Ordered best-first
     * @return array<int, array<string, mixed>>
     */
    public static function hybridFuse(array $bm25Hits, array $semanticHits, float $k = 60.0): array
    {
        $byKey = [];
        $scores = [];

        foreach ($bm25Hits as $rank => $hit) {
            $key = self::hitKey($hit);
            $byKey[$key] = $hit;
            $scores[$key] = ($scores[$key] ?? 0.0) + (1.0 / ($k + $rank + 1));
            $byKey[$key]['match_mode'] = 'keyword';
        }

        foreach ($semanticHits as $rank => $hit) {
            $key = self::hitKey($hit);
            if (! isset($byKey[$key])) {
                $byKey[$key] = $hit;
                $byKey[$key]['match_mode'] = 'semantic';
            } else {
                $byKey[$key]['match_mode'] = 'hybrid';
            }
            $scores[$key] = ($scores[$key] ?? 0.0) + (1.0 / ($k + $rank + 1));
        }

        $merged = [];
        foreach ($byKey as $key => $hit) {
            $hit['rrf_score'] = round($scores[$key], 6);
            $merged[] = $hit;
        }

        usort($merged, static fn (array $a, array $b): int => ($b['rrf_score'] ?? 0.0) <=> ($a['rrf_score'] ?? 0.0));

        return $merged;
    }

    /**
     * Metadata-aware reranker: boosts exact phrase hits, OS/platform/firmware matches,
     * `company_standard` trust tier, and `approved` documents over `deprecated`/`superseded`.
     *
     * @param array<int, array<string, mixed>> $hits
     * @param array{os?: string|null, platform?: string|null, firmware?: string|null} $context
     * @return array<int, array<string, mixed>>
     */
    public static function rerank(array $hits, string $query, array $context = []): array
    {
        $qLower = strtolower(trim($query));
        $wantOs = strtolower(trim((string) ($context['os'] ?? '')));
        $wantPlatform = strtolower(trim((string) ($context['platform'] ?? '')));
        $wantFw = strtolower(trim((string) ($context['firmware'] ?? '')));

        foreach ($hits as &$h) {
            $score = (float) ($h['rrf_score'] ?? 0.01) * 100.0;
            $excerpt = strtolower((string) ($h['excerpt'] ?? ''));

            if ($qLower !== '' && strlen($qLower) >= 4 && str_contains($excerpt, $qLower)) {
                $score += 15.0; // Exact phrase match
            }
            if ($wantOs !== '' && strtolower((string) ($h['os'] ?? '')) === $wantOs) {
                $score += 20.0;
            }
            if ($wantPlatform !== '' && str_contains(strtolower((string) ($h['platform'] ?? '')), $wantPlatform)) {
                $score += 15.0;
            }
            if ($wantFw !== '' && str_starts_with(strtolower((string) ($h['firmware'] ?? '')), $wantFw)) {
                $score += 10.0;
            }
            if (($h['knowledge_tier'] ?? '') === 'company_standard') {
                $score += 12.0;
            }
            $status = strtolower((string) ($h['status'] ?? 'approved'));
            if ($status === 'approved') {
                $score += 5.0;
            } elseif ($status === 'deprecated' || $status === 'superseded') {
                $score -= 25.0;
            }
            $h['rerank_score'] = round($score, 3);
        }
        unset($h);

        usort($hits, static fn (array $a, array $b): int => ($b['rerank_score'] ?? 0.0) <=> ($a['rerank_score'] ?? 0.0));

        return $hits;
    }

    /** @param array<string, mixed> $hit */
    private static function hitKey(array $hit): string
    {
        return (string) ($hit['manual'] ?? '').'|'.(int) ($hit['page'] ?? 1).'|'.substr(sha1((string) ($hit['excerpt'] ?? '')), 0, 12);
    }
}
