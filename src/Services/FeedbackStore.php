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
