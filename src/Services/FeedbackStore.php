<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Tracks thumbs-up / thumbs-down AI answer feedback and Skills/Model quality
 * analytics in `storage/app/librenms-ai/feedback.json` (zero DB migrations).
 */
final class FeedbackStore
{
    // 8 Structured Investigation Quality Feedback Categories (v2.28.0 — Section 6.2 #11)
    public const CAT_CORRECT_DIAGNOSIS = 'correct_diagnosis';
    public const CAT_INCORRECT_DIAGNOSIS = 'incorrect_diagnosis';
    public const CAT_CORRECT_INCOMPLETE_EVIDENCE = 'correct_with_incomplete_evidence';
    public const CAT_INCORRECT_DEVICE = 'incorrect_device_identification';
    public const CAT_INCORRECT_VENDOR = 'incorrect_vendor_interpretation';
    public const CAT_MISSING_TOOL = 'missing_tool';
    public const CAT_UNNECESSARY_TOOL = 'unnecessary_tool_execution';
    public const CAT_UNSUPPORTED_CONCLUSION = 'unsupported_conclusion';

    public const STRUCTURED_CATEGORIES = [
        self::CAT_CORRECT_DIAGNOSIS,
        self::CAT_INCORRECT_DIAGNOSIS,
        self::CAT_CORRECT_INCOMPLETE_EVIDENCE,
        self::CAT_INCORRECT_DEVICE,
        self::CAT_INCORRECT_VENDOR,
        self::CAT_MISSING_TOOL,
        self::CAT_UNNECESSARY_TOOL,
        self::CAT_UNSUPPORTED_CONCLUSION,
    ];

    private const MAX_ENTRIES = 1000;

    private readonly string $filePath;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null && $filePath !== '') {
            $this->filePath = $filePath;
        } elseif (function_exists('storage_path')) {
            $this->filePath = storage_path('app/librenms-ai/feedback.json');
        } else {
            $this->filePath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-feedback.json';
        }
    }

    /**
     * @param array<int, string> $matchedSkills
     * @return array<string, mixed>
     */
    public function record(
        string $rating,
        string $reason,
        string $model,
        int $steps,
        array $matchedSkills,
        int $userId,
        string $username
    ): array {
        $normRating = strtolower(trim($rating)) === 'down' ? 'down' : 'up';
        $entry = [
            'id' => 'fb_'.bin2hex(random_bytes(6)),
            'rating' => $normRating,
            'reason' => substr(trim($reason), 0, 300),
            'model' => substr(trim($model) ?: 'default', 0, 80),
            'steps' => max(0, min(30, $steps)),
            'matched_skills' => array_values(array_filter(array_map(
                static fn ($s): string => substr(trim((string) $s), 0, 64),
                array_slice($matchedSkills, 0, 5)
            ))),
            'user_id' => $userId,
            'username' => substr(trim($username) ?: ('user_'.$userId), 0, 64),
            'ts' => gmdate('c'),
        ];

        $rows = $this->readAll();
        array_unshift($rows, $entry);
        if (count($rows) > self::MAX_ENTRIES) {
            $rows = array_slice($rows, 0, self::MAX_ENTRIES);
        }
        $this->writeAll($rows);

        return $entry;
    }

    /**
     * #11: Records structured investigation quality feedback from an engineer so verified
     * feedback can be converted directly into benchmark regression scenarios.
     *
     * @param array{
     *   category: string,
     *   question?: string,
     *   expected_finding?: string,
     *   expected_tools?: array<int, string>,
     *   reason?: string,
     *   model?: string,
     *   steps?: int,
     *   matched_skills?: array<int, string>,
     *   verified?: bool,
     *   user_id?: int,
     *   username?: string
     * } $payload
     * @return array<string, mixed>
     */
    public function recordStructured(array $payload): array
    {
        $cat = strtolower(trim((string) ($payload['category'] ?? '')));
        if (! in_array($cat, self::STRUCTURED_CATEGORIES, true)) {
            $cat = self::CAT_INCORRECT_DIAGNOSIS;
        }
        $isPositive = in_array($cat, [self::CAT_CORRECT_DIAGNOSIS, self::CAT_CORRECT_INCOMPLETE_EVIDENCE], true);
        $userId = (int) ($payload['user_id'] ?? 0);
        $username = substr(trim((string) ($payload['username'] ?? '')) ?: ('user_'.$userId), 0, 64);

        $entry = [
            'id' => 'fb_'.bin2hex(random_bytes(6)),
            'rating' => $isPositive ? 'up' : 'down',
            'category' => $cat,
            'reason' => substr(trim((string) ($payload['reason'] ?? '')), 0, 400),
            'question' => substr(trim((string) ($payload['question'] ?? '')), 0, 400),
            'expected_finding' => substr(trim((string) ($payload['expected_finding'] ?? '')), 0, 300),
            'expected_tools' => array_values(array_map('strval', (array) ($payload['expected_tools'] ?? []))),
            'verified' => ! empty($payload['verified']),
            'model' => substr(trim((string) ($payload['model'] ?? 'default')) ?: 'default', 0, 80),
            'steps' => max(0, min(30, (int) ($payload['steps'] ?? 0))),
            'matched_skills' => array_values(array_filter(array_map(
                static fn ($s): string => substr(trim((string) $s), 0, 64),
                array_slice((array) ($payload['matched_skills'] ?? []), 0, 5)
            ))),
            'user_id' => $userId,
            'username' => $username,
            'ts' => gmdate('c'),
        ];

        $rows = $this->readAll();
        array_unshift($rows, $entry);
        if (count($rows) > self::MAX_ENTRIES) {
            $rows = array_slice($rows, 0, self::MAX_ENTRIES);
        }
        $this->writeAll($rows);

        return $entry;
    }

    /**
     * Converts verified structured engineer feedback entries into benchmark regression scenarios.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportVerifiedToBenchmarks(): array
    {
        $rows = $this->readAll();
        $scenarios = [];
        $seq = 1;

        foreach ($rows as $r) {
            if (empty($r['verified']) || empty($r['question']) || empty($r['expected_finding'])) {
                continue;
            }
            $kws = array_values(array_filter(
                preg_split('/[^a-z0-9]+/i', strtolower((string) $r['expected_finding'])) ?: [],
                static fn (string $w): bool => strlen($w) >= 4
            ));
            $scenarios[] = [
                'id' => sprintf('fb_bench_%03d', $seq++),
                'source_feedback_id' => (string) ($r['id'] ?? ''),
                'feedback_category' => (string) ($r['category'] ?? ''),
                'scenario' => (string) $r['expected_finding'],
                'expected_finding' => (string) $r['expected_finding'],
                'expected_keywords' => array_slice(array_values(array_unique($kws)), 0, 5),
                'expected_tools' => (array) ($r['expected_tools'] ?? []),
                'question' => (string) $r['question'],
            ];
        }

        return $scenarios;
    }

    /**
     * @return array{
     *   total: int,
     *   up: int,
     *   down: int,
     *   helpful_pct: float,
     *   avg_steps: float,
     *   by_model: array<int, array{model: string, total: int, up: int, down: int, helpful_pct: float}>,
     *   top_skills: array<int, array{skill: string, total: int, up: int, helpful_pct: float}>,
     *   recent_negative: array<int, array<string, mixed>>
     * }
     */
    public function summary(): array
    {
        $rows = $this->readAll();
        $total = count($rows);
        $up = 0;
        $down = 0;
        $stepsSum = 0;
        $models = [];
        $skills = [];
        $recentNeg = [];

        foreach ($rows as $r) {
            $isUp = ($r['rating'] ?? 'up') === 'up';
            if ($isUp) {
                $up++;
            } else {
                $down++;
                if (count($recentNeg) < 10) {
                    $recentNeg[] = $r;
                }
            }
            $stepsSum += (int) ($r['steps'] ?? 0);

            $m = (string) ($r['model'] ?? 'default');
            if (! isset($models[$m])) {
                $models[$m] = ['model' => $m, 'total' => 0, 'up' => 0, 'down' => 0, 'helpful_pct' => 0.0];
            }
            $models[$m]['total']++;
            if ($isUp) {
                $models[$m]['up']++;
            } else {
                $models[$m]['down']++;
            }

            foreach ((array) ($r['matched_skills'] ?? []) as $sk) {
                $sk = trim((string) $sk);
                if ($sk === '') {
                    continue;
                }
                if (! isset($skills[$sk])) {
                    $skills[$sk] = ['skill' => $sk, 'total' => 0, 'up' => 0, 'helpful_pct' => 0.0];
                }
                $skills[$sk]['total']++;
                if ($isUp) {
                    $skills[$sk]['up']++;
                }
            }
        }

        $byModel = array_values($models);
        foreach ($byModel as &$bm) {
            $bm['helpful_pct'] = $bm['total'] > 0 ? round(($bm['up'] / $bm['total']) * 100, 1) : 0.0;
        }
        unset($bm);
        usort($byModel, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        $topSkills = array_values($skills);
        foreach ($topSkills as &$ts) {
            $ts['helpful_pct'] = $ts['total'] > 0 ? round(($ts['up'] / $ts['total']) * 100, 1) : 0.0;
        }
        unset($ts);
        usort($topSkills, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return [
            'total' => $total,
            'up' => $up,
            'down' => $down,
            'helpful_pct' => $total > 0 ? round(($up / $total) * 100, 1) : 0.0,
            'avg_steps' => $total > 0 ? round($stepsSum / $total, 1) : 0.0,
            'by_model' => array_slice($byModel, 0, 10),
            'top_skills' => array_slice($topSkills, 0, 10),
            'recent_negative' => $recentNeg,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readAll(): array
    {
        if (! is_file($this->filePath)) {
            return [];
        }
        try {
            $raw = file_get_contents($this->filePath);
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
    private function writeAll(array $rows): void
    {
        $dir = dirname($this->filePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
            @chmod($this->filePath, 0640);
        }
    }
}
