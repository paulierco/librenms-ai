<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Persistent Knowledge & Learning Engine stored under `storage/app/librenms-ai/knowledge/`
 * (zero DB migrations). Manages:
 * - Approved Learned Rules (global org rules + private per-user rules)
 * - Saved Query Patterns (few-shot question -> winning MCP/plugin tool sequences)
 * - Deterministic auto-suggested hints extracted from tool execution traces
 */
final class KnowledgeStore
{
    private const MAX_RULES = 100;
    private const MAX_PATTERNS = 80;

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/knowledge');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-knowledge';
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalRules(): array
    {
        return $this->readJson($this->baseDir.'/global_rules.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserRules(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->readJson($this->baseDir.'/user_'.$userId.'_rules.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listGlobalPatterns(): array
    {
        return $this->readJson($this->baseDir.'/global_patterns.json');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUserPatterns(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return $this->readJson($this->baseDir.'/user_'.$userId.'_patterns.json');
    }

    /**
     * Adds a learned rule (either global or strictly private to $userId).
     *
     * @return array<string, mixed>
     */
    public function addRule(string $text, string $scope, int $userId, string $username, string $source = 'remember'): array
    {
        $clean = substr(trim($text), 0, 800);
        $isGlobal = $scope === 'global';
        $path = $isGlobal ? $this->baseDir.'/global_rules.json' : $this->baseDir.'/user_'.$userId.'_rules.json';
        $list = $this->readJson($path);

        // Deduplicate exact matches
        foreach ($list as $existing) {
            if (strtolower(trim((string) ($existing['text'] ?? ''))) === strtolower($clean)) {
                return $existing;
            }
        }

        $entry = [
            'id' => 'r_'.bin2hex(random_bytes(6)),
            'text' => $clean,
            'scope' => $isGlobal ? 'global' : 'personal',
            'source' => $source,
            'created_by' => $username !== '' ? $username : ('user_'.$userId),
            'created_at' => gmdate('c'),
        ];

        array_unshift($list, $entry);
        if (count($list) > self::MAX_RULES) {
            $list = array_slice($list, 0, self::MAX_RULES);
        }
        $this->writeJson($path, $list);

        return $entry;
    }

    public function deleteRule(string $ruleId, string $scope, int $userId): bool
    {
        $isGlobal = $scope === 'global';
        if (! $isGlobal && $userId <= 0) {
            return false;
        }
        $path = $isGlobal ? $this->baseDir.'/global_rules.json' : $this->baseDir.'/user_'.$userId.'_rules.json';
        $list = $this->readJson($path);
        $before = count($list);
        $next = array_values(array_filter($list, static fn (array $r): bool => ($r['id'] ?? '') !== $ruleId));
        if (count($next) === $before) {
            return false;
        }
        $this->writeJson($path, $next);

        return true;
    }

    /**
     * Saves a successful question -> tool-sequence pattern for few-shot retrieval.
     *
     * @param array<int, string> $tools
     * @return array<string, mixed>
     */
    public function addPattern(string $question, array $tools, string $note, string $scope, int $userId, string $username): array
    {
        $cleanQ = substr(trim($question), 0, 400);
        $cleanTools = array_values(array_unique(array_filter(array_map(
            static fn ($t): string => trim((string) $t),
            $tools
        ))));
        $isGlobal = $scope === 'global';
        $path = $isGlobal ? $this->baseDir.'/global_patterns.json' : $this->baseDir.'/user_'.$userId.'_patterns.json';
        $list = $this->readJson($path);

        $entry = [
            'id' => 'p_'.bin2hex(random_bytes(6)),
            'question' => $cleanQ,
            'tools' => array_slice($cleanTools, 0, 10),
            'note' => substr(trim($note), 0, 300),
            'scope' => $isGlobal ? 'global' : 'personal',
            'created_by' => $username !== '' ? $username : ('user_'.$userId),
            'created_at' => gmdate('c'),
        ];

        array_unshift($list, $entry);
        if (count($list) > self::MAX_PATTERNS) {
            $list = array_slice($list, 0, self::MAX_PATTERNS);
        }
        $this->writeJson($path, $list);

        return $entry;
    }

    public function deletePattern(string $patternId, string $scope, int $userId): bool
    {
        $isGlobal = $scope === 'global';
        if (! $isGlobal && $userId <= 0) {
            return false;
        }
        $path = $isGlobal ? $this->baseDir.'/global_patterns.json' : $this->baseDir.'/user_'.$userId.'_patterns.json';
        $list = $this->readJson($path);
        $before = count($list);
        $next = array_values(array_filter($list, static fn (array $p): bool => ($p['id'] ?? '') !== $patternId));
        if (count($next) === $before) {
            return false;
        }
        $this->writeJson($path, $next);

        return true;
    }

    /**
     * Retrieves relevant approved rules (global + user's private rules) and top matching
     * few-shot query patterns for injection into the AI system prompt.
     *
     * @return array{rules: array<int, string>, patterns: array<int, array<string, mixed>>}
     */
    public function matchForQuery(int $userId, string $question, int $maxRules = 15, int $maxPatterns = 3): array
    {
        $allRules = array_merge($this->listGlobalRules(), $this->listUserRules($userId));
        $qTokens = self::tokenize($question);

        // Score rules: rules mentioning words from the query rank higher, all recent global rules still included up to limit
        $scoredRules = [];
        foreach ($allRules as $idx => $r) {
            $txt = trim((string) ($r['text'] ?? ''));
            if ($txt === '') {
                continue;
            }
            $overlap = self::overlapScore($qTokens, self::tokenize($txt));
            $scoredRules[] = ['score' => $overlap * 10 + (($r['scope'] ?? '') === 'global' ? 2 : 1), 'idx' => $idx, 'text' => $txt];
        }
        usort($scoredRules, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));
        $selectedRules = array_map(
            static fn (array $row): string => $row['text'],
            array_slice($scoredRules, 0, $maxRules)
        );

        // Match top few-shot query patterns with at least 1 meaningful keyword overlap
        $allPatterns = array_merge($this->listGlobalPatterns(), $this->listUserPatterns($userId));
        $scoredPatterns = [];
        foreach ($allPatterns as $idx => $p) {
            $pText = (string) ($p['question'] ?? '').' '.(string) ($p['note'] ?? '');
            $overlap = self::overlapScore($qTokens, self::tokenize($pText));
            if ($overlap >= 1) {
                $scoredPatterns[] = ['score' => $overlap, 'idx' => $idx, 'pattern' => $p];
            }
        }
        usort($scoredPatterns, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: ($a['idx'] <=> $b['idx']));
        $selectedPatterns = array_map(
            static fn (array $row): array => $row['pattern'],
            array_slice($scoredPatterns, 0, $maxPatterns)
        );

        return [
            'rules' => $selectedRules,
            'patterns' => $selectedPatterns,
        ];
    }

    /**
     * Deterministic, zero-extra-LLM-cost hint detector that analyzes tool execution traces
     * to propose helpful operational rules for human approval.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array<int, array{kind: string, text: string}>
     */
    public static function suggestHintsFromTrace(array $toolsUsed): array
    {
        if ($toolsUsed === []) {
            return [];
        }

        $suggestions = [];
        $hadEmptySyslog = false;
        $graylogSuccessDevice = null;

        foreach ($toolsUsed as $t) {
            if (! is_array($t)) {
                continue;
            }
            $name = strtolower((string) ($t['name'] ?? ''));
            $preview = strtolower((string) ($t['preview'] ?? ''));
            $args = is_array($t['arguments'] ?? null) ? $t['arguments'] : [];

            if ($name === 'logs_syslog' && (str_contains($preview, '"count":0') || str_contains($preview, '"logs":[]') || str_contains($preview, '[]'))) {
                $hadEmptySyslog = true;
            }
            if ($name === 'plugin_graylog_device_logs' && empty($t['is_error']) && ! str_contains($preview, '"total":0')) {
                $devLabel = (string) ($args['hostname'] ?? '');
                if ($devLabel === '' && ! empty($args['device_id'])) {
                    $devLabel = 'device_id='.(int) $args['device_id'];
                }
                if ($devLabel !== '') {
                    $graylogSuccessDevice = $devLabel;
                }
            }
        }

        if ($hadEmptySyslog && $graylogSuccessDevice !== null) {
            $suggestions[] = [
                'kind' => 'rule',
                'text' => "For {$graylogSuccessDevice}, logs are stored in Graylog (not LibreNMS native syslog) — query plugin_graylog_device_logs directly.",
            ];
        }

        return $suggestions;
    }

    /**
     * @return array<int, string>
     */
    private static function tokenize(string $text): array
    {
        $words = preg_split('/[^a-z0-9._-]+/i', strtolower($text)) ?: [];
        $stop = ['the', 'and', 'for', 'with', 'from', 'that', 'this', 'are', 'was', 'have', 'has', 'can', 'you', 'what', 'show', 'check', 'get', 'list', 'all'];

        return array_values(array_unique(array_filter(
            $words,
            static fn (string $w): bool => strlen($w) >= 3 && ! in_array($w, $stop, true)
        )));
    }

    /**
     * @param array<int, string> $a
     * @param array<int, string> $b
     */
    private static function overlapScore(array $a, array $b): int
    {
        if ($a === [] || $b === []) {
            return 0;
        }

        return count(array_intersect($a, $b));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readJson(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        try {
            $raw = file_get_contents($path);
            if ($raw === false || trim($raw) === '') {
                return [];
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeJson(string $path, array $rows): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }
    }
}
