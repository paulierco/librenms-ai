<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Automatic Model Routing (v2.14.0 — Section 4.3).
 *
 * Classifies investigation complexity and routes to the best configured LLM model profile
 * (ideal for local Mac Studio / Ollama / vLLM multi-model setups):
 *   - deterministic_lookup  -> fast/minimal model (Find device by hostname, Find MAC)
 *   - fast_summary          -> fast local model   (Summarize alerts, Search documentation)
 *   - long_context          -> long-context model (Compare configurations, fleet drift)
 *   - strong_reasoning      -> strong reasoning   (Site outage, migration plan, storm/loop, AOS VC)
 */
final class ModelRouterService
{
    public const STRATEGY_DETERMINISTIC = 'deterministic_lookup';
    public const STRATEGY_FAST_SUMMARY = 'fast_summary';
    public const STRATEGY_LONG_CONTEXT = 'long_context';
    public const STRATEGY_STRONG_REASONING = 'strong_reasoning';

    /**
     * Classifies the complexity strategy for a user request.
     *
     * @param array<string, mixed> $pageContext
     * @return array{strategy: string, reason: string}
     */
    public static function classify(string $question, array $pageContext = []): array
    {
        $q = strtolower(trim($question));

        // Strong reasoning: multi-hop outages, migrations, root-cause storms, AOS VC, postmortems
        if (preg_match('/\b(outage|migration|migrate|playbook|ansible|root\s+cause|correlat|blast\s+radius|storm|loop|split[\s-]?brain|virtual\s+chassis|postmortem|lan[\s_-]?trace|path\s+between|architecture|design|why\s+did)\b/', $q) === 1) {
            return ['strategy' => self::STRATEGY_STRONG_REASONING, 'reason' => 'Complex multi-step reasoning or outage/migration planning'];
        }

        // Long-context: config comparisons, Oxidized diffs, fleet drift, large manual/log audits
        if (preg_match('/\b(compare\s+config\w*|oxidized[\s_-]?diff|config[\s_-]?diff|drift|running[\s_-]?config|full\s+config|compliance|audit\s+all|change[\s_-]?validate)\b/', $q) === 1) {
            return ['strategy' => self::STRATEGY_LONG_CONTEXT, 'reason' => 'Configuration comparison or large-context audit'];
        }

        // Deterministic lookup: simple hostname/IP/MAC locate
        if (preg_match('/\b(find\s+device|find\s+mac|locate|where\s+is|lookup\s+ip|show\s+device)\b/', $q) === 1 && strlen($q) <= 140) {
            return ['strategy' => self::STRATEGY_DETERMINISTIC, 'reason' => 'Direct lookup with minimal reasoning required'];
        }

        // Fast summary: alert summaries, doc searches, quick status checks
        if (preg_match('/\b(summarize|summary|list\s+alerts|search\s+doc|manual|status|morning|briefing|quick)\b/', $q) === 1) {
            return ['strategy' => self::STRATEGY_FAST_SUMMARY, 'reason' => 'Summary or documentation retrieval'];
        }

        return ['strategy' => self::STRATEGY_FAST_SUMMARY, 'reason' => 'Default balanced/fast strategy'];
    }

    /**
     * Picks the best matching configured model profile for the classified strategy.
     * Returns null when no specialized profile matches (caller uses the default profile).
     *
     * @param array<int, array<string, mixed>> $profiles Configured model profiles from SettingsStore
     * @param array<string, mixed> $pageContext
     * @return array{strategy: string, reason: string, profile_id: string|null, profile_label: string|null}
     */
    public static function route(string $question, array $profiles, array $pageContext = []): array
    {
        $cls = self::classify($question, $pageContext);
        $strategy = $cls['strategy'];

        if ($profiles === []) {
            return [
                'strategy' => $strategy,
                'reason' => $cls['reason'],
                'profile_id' => null,
                'profile_label' => null,
            ];
        }

        $labelPatterns = match ($strategy) {
            self::STRATEGY_STRONG_REASONING => '/\b(reason\w*|strong|opus|o1|o3|o4|r1|qwq|70b|72b|120b|235b)\b/i',
            self::STRATEGY_LONG_CONTEXT => '/\b(long|128k|200k|1m)\b/i',
            self::STRATEGY_DETERMINISTIC, self::STRATEGY_FAST_SUMMARY => '/\b(fast|mini|flash|haiku|small|lite|7b|8b|9b|14b|nano|instant)\b/i',
            default => '/.*/',
        };
        $fallbackPatterns = match ($strategy) {
            self::STRATEGY_STRONG_REASONING => '/\b(pro|sonnet|gpt-4o|gpt-5)\b/i',
            self::STRATEGY_LONG_CONTEXT => '/\b(gemini|claude|sonnet|pro|llama-4)\b/i',
            default => $labelPatterns,
        };

        $best = null;
        $bestScore = 0;
        foreach ($profiles as $p) {
            if (! is_array($p) || empty($p['id'])) {
                continue;
            }
            $haystack = strtolower((string) ($p['label'] ?? '').' '.(string) ($p['model'] ?? ''));
            $score = 0;
            if (preg_match($labelPatterns, $haystack) === 1) {
                $score += 100;
            } elseif (preg_match($fallbackPatterns, $haystack) === 1) {
                $score += 40;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $p;
            }
        }

        if ($best !== null) {
            return [
                'strategy' => $strategy,
                'reason' => $cls['reason'],
                'profile_id' => (string) $best['id'],
                'profile_label' => (string) ($best['label'] ?? $best['model'] ?? $best['id']),
            ];
        }

        return [
            'strategy' => $strategy,
            'reason' => $cls['reason'],
            'profile_id' => null,
            'profile_label' => null,
        ];
    }
}
