<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use RuntimeException;

/**
 * Background Investigations Queue Store (v2.14.0 — Section 4.4).
 *
 * Enables long-running investigations that continue after the browser closes:
 *   - Priority queue: live_incident (100) > normal (50) > scheduled_report (10)
 *   - Per-engineer active concurrency cap (default max 2 active per user)
 *   - Live progress event log (streamable/pollable by UI)
 *   - Cancellation (`cancelled`), failure recovery, and resuming `interrupted` jobs
 *   - Atomic flock(LOCK_EX) JSON persistence (zero DB migrations)
 */
final class BackgroundInvestigationStore
{
    public const PRIORITY_LIVE_INCIDENT = 'live_incident';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_SCHEDULED = 'scheduled_report';

    private const MAX_JOBS = 120;
    private const MAX_ACTIVE_PER_USER = 2;

    private readonly string $storePath;
    private readonly string $lockPath;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $dir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $dir = storage_path('app/librenms-ai/background_investigations');
        } else {
            $dir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-bg-inv';
        }
        $this->storePath = $dir.'/jobs.json';
        $this->lockPath = $dir.'/jobs.lock';
    }

    /**
     * Enqueues a new background investigation with per-user concurrency enforcement.
     *
     * @param array<string, mixed> $pageContext
     * @return array<string, mixed>
     */
    public function enqueue(
        int $userId,
        string $username,
        string $question,
        array $pageContext = [],
        string $priority = self::PRIORITY_NORMAL,
        ?string $modelProfile = null,
        ?string $personaId = null
    ): array {
        $q = trim($question);
        if ($q === '') {
            throw new RuntimeException('Investigation question cannot be empty.');
        }
        $prio = self::normalizePriority($priority);

        return $this->withLock(static function (array $jobs) use ($userId, $username, $q, $pageContext, $prio, $modelProfile, $personaId): array {
            $activeForUser = 0;
            foreach ($jobs as $j) {
                if ((int) ($j['user_id'] ?? 0) === $userId && in_array((string) ($j['status'] ?? ''), ['queued', 'running'], true)) {
                    $activeForUser++;
                }
            }
            if ($userId > 0 && $activeForUser >= self::MAX_ACTIVE_PER_USER) {
                throw new RuntimeException('Concurrency limit reached: maximum '.self::MAX_ACTIVE_PER_USER.' active background investigations per engineer. Cancel or wait for one to finish.');
            }

            $now = gmdate('c');
            $job = [
                'id' => 'inv_'.bin2hex(random_bytes(8)),
                'user_id' => $userId,
                'username' => $username,
                'question' => $q,
                'page_context' => $pageContext,
                'priority' => $prio,
                'priority_weight' => self::priorityWeight($prio),
                'model_profile' => $modelProfile,
                'assigned_model' => $modelProfile ?: 'default',
                'current_tool' => null,
                'persona_id' => $personaId,
                'status' => 'queued', // queued | running | completed | failed | cancelled | interrupted
                'progress' => [['at' => $now, 'text' => 'Queued for background execution (priority: '.$prio.').']],
                'reply' => null,
                'tools_used' => [],
                'tokens_used' => 0,
                'cost_usd' => 0.0,
                'duration_ms' => 0,
                'error' => null,
                'created_at' => $now,
                'started_at' => null,
                'completed_at' => null,
                'updated_at' => $now,
            ];

            array_unshift($jobs, $job);
            if (count($jobs) > self::MAX_JOBS) {
                $jobs = array_slice($jobs, 0, self::MAX_JOBS);
            }

            return ['jobs' => $jobs, 'result' => $job];
        });
    }

    /**
     * Claims the highest-priority `queued` (or `interrupted`) job for execution,
     * enforcing a global simultaneous running-job cap across all engineers.
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(int $maxGlobalRunning = 4): ?array
    {
        $maxGlobalRunning = max(1, min(20, $maxGlobalRunning));

        return $this->withLock(static function (array $jobs) use ($maxGlobalRunning): array {
            $runningGlobal = 0;
            foreach ($jobs as $j) {
                if (($j['status'] ?? '') === 'running') {
                    $runningGlobal++;
                }
            }
            if ($runningGlobal >= $maxGlobalRunning) {
                return ['jobs' => $jobs, 'result' => null];
            }

            $bestIdx = null;
            $bestWeight = -1;
            $bestCreated = PHP_INT_MAX;

            foreach ($jobs as $idx => $j) {
                $st = (string) ($j['status'] ?? '');
                if ($st !== 'queued' && $st !== 'interrupted') {
                    continue;
                }
                $w = (int) ($j['priority_weight'] ?? self::priorityWeight((string) ($j['priority'] ?? self::PRIORITY_NORMAL)));
                $ts = strtotime((string) ($j['created_at'] ?? '')) ?: 0;
                if ($w > $bestWeight || ($w === $bestWeight && $ts < $bestCreated)) {
                    $bestIdx = $idx;
                    $bestWeight = $w;
                    $bestCreated = $ts;
                }
            }

            if ($bestIdx === null) {
                return ['jobs' => $jobs, 'result' => null];
            }

            $now = gmdate('c');
            $wasInterrupted = ($jobs[$bestIdx]['status'] ?? '') === 'interrupted';
            $jobs[$bestIdx]['status'] = 'running';
            $jobs[$bestIdx]['started_at'] = $jobs[$bestIdx]['started_at'] ?? $now;
            $jobs[$bestIdx]['updated_at'] = $now;
            $jobs[$bestIdx]['progress'][] = [
                'at' => $now,
                'text' => $wasInterrupted ? 'Resuming interrupted investigation…' : 'Investigation started in background worker…',
            ];

            return ['jobs' => $jobs, 'result' => $jobs[$bestIdx]];
        });
    }

    public function appendProgress(string $jobId, string $text): bool
    {
        return (bool) $this->withLock(static function (array $jobs) use ($jobId, $text): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId) {
                    if (($j['status'] ?? '') === 'cancelled') {
                        return ['jobs' => $jobs, 'result' => false];
                    }
                    $jobs[$idx]['progress'][] = ['at' => gmdate('c'), 'text' => trim($text)];
                    if (count($jobs[$idx]['progress']) > 60) {
                        $jobs[$idx]['progress'] = array_slice($jobs[$idx]['progress'], -60);
                    }
                    $jobs[$idx]['updated_at'] = gmdate('c');

                    return ['jobs' => $jobs, 'result' => true];
                }
            }

            return ['jobs' => $jobs, 'result' => false];
        });
    }

    /**
     * Updates live tool activity and resolved model assignment for a running job.
     */
    public function updateToolActivity(string $jobId, string $toolName, ?string $assignedModel = null): bool
    {
        return (bool) $this->withLock(static function (array $jobs) use ($jobId, $toolName, $assignedModel): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId && ($j['status'] ?? '') === 'running') {
                    $now = gmdate('c');
                    $jobs[$idx]['current_tool'] = trim($toolName);
                    if ($assignedModel !== null && trim($assignedModel) !== '') {
                        $jobs[$idx]['assigned_model'] = trim($assignedModel);
                    }
                    $jobs[$idx]['updated_at'] = $now;
                    $jobs[$idx]['progress'][] = ['at' => $now, 'text' => 'Running tool: '.trim($toolName)];

                    return ['jobs' => $jobs, 'result' => true];
                }
            }

            return ['jobs' => $jobs, 'result' => false];
        });
    }

    /**
     * @param array<int, array<string, mixed>> $toolsUsed
     * @param array{model?: string, tokens_used?: int, cost_usd?: float, duration_ms?: int} $costMeta
     */
    public function markCompleted(string $jobId, string $reply, array $toolsUsed = [], array $costMeta = []): void
    {
        $this->withLock(static function (array $jobs) use ($jobId, $reply, $toolsUsed, $costMeta): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId && ($j['status'] ?? '') !== 'cancelled') {
                    $now = gmdate('c');
                    $jobs[$idx]['status'] = 'completed';
                    $jobs[$idx]['current_tool'] = null;
                    $jobs[$idx]['reply'] = $reply;
                    $jobs[$idx]['tools_used'] = $toolsUsed;
                    if (! empty($costMeta['model'])) {
                        $jobs[$idx]['assigned_model'] = (string) $costMeta['model'];
                    }
                    $jobs[$idx]['tokens_used'] = max(0, (int) ($costMeta['tokens_used'] ?? ($jobs[$idx]['tokens_used'] ?? 0)));
                    $jobs[$idx]['cost_usd'] = round(max(0.0, (float) ($costMeta['cost_usd'] ?? ($jobs[$idx]['cost_usd'] ?? 0.0))), 4);
                    $durMs = isset($costMeta['duration_ms']) ? (int) $costMeta['duration_ms'] : 0;
                    if ($durMs <= 0 && ! empty($jobs[$idx]['started_at'])) {
                        $stTs = strtotime((string) $jobs[$idx]['started_at']);
                        if ($stTs !== false) {
                            $durMs = max(0, (time() - $stTs) * 1000);
                        }
                    }
                    $jobs[$idx]['duration_ms'] = $durMs;
                    $jobs[$idx]['completed_at'] = $now;
                    $jobs[$idx]['updated_at'] = $now;
                    $jobs[$idx]['progress'][] = ['at' => $now, 'text' => 'Investigation completed.'];
                    break;
                }
            }

            return ['jobs' => $jobs, 'result' => null];
        });
    }

    /**
     * Returns team-level background investigation workload visibility:
     * running jobs, priority-ordered waiting queue, estimated completion times,
     * model assignments, live tool activity, and historical execution cost.
     *
     * @return array{
     *   running: array<int, array<string, mixed>>,
     *   waiting: array<int, array<string, mixed>>,
     *   counts: array{running: int, waiting: int, completed: int, cancelled: int, failed: int},
     *   historical_cost: array{completed_jobs: int, total_tokens: int, total_cost_usd: float, avg_duration_s: float, by_model: array<string, array{jobs: int, tokens: int, cost_usd: float}>}
     * }
     */
    public function teamWorkloadOverview(int $fallbackDurationSeconds = 25): array
    {
        $jobs = $this->readUnsafe();
        $running = [];
        $waiting = [];
        $completed = 0;
        $cancelled = 0;
        $failed = 0;
        $totalTokens = 0;
        $totalCost = 0.0;
        $durSumMs = 0;
        $durCount = 0;
        $byModel = [];

        foreach ($jobs as $j) {
            $st = (string) ($j['status'] ?? '');
            if ($st === 'completed') {
                $completed++;
                $toks = (int) ($j['tokens_used'] ?? 0);
                $cost = (float) ($j['cost_usd'] ?? 0.0);
                $dur = (int) ($j['duration_ms'] ?? 0);
                $totalTokens += $toks;
                $totalCost += $cost;
                if ($dur > 0) {
                    $durSumMs += $dur;
                    $durCount++;
                }
                $m = (string) ($j['assigned_model'] ?? $j['model_profile'] ?? 'default');
                if (! isset($byModel[$m])) {
                    $byModel[$m] = ['jobs' => 0, 'tokens' => 0, 'cost_usd' => 0.0];
                }
                $byModel[$m]['jobs']++;
                $byModel[$m]['tokens'] += $toks;
                $byModel[$m]['cost_usd'] = round($byModel[$m]['cost_usd'] + $cost, 4);
            } elseif ($st === 'cancelled') {
                $cancelled++;
            } elseif ($st === 'failed') {
                $failed++;
            }
        }

        $avgSec = $durCount > 0 ? max(5, (int) round(($durSumMs / $durCount) / 1000)) : max(5, $fallbackDurationSeconds);
        $nowTs = time();

        foreach ($jobs as $j) {
            $st = (string) ($j['status'] ?? '');
            if ($st === 'running') {
                $stTs = strtotime((string) ($j['started_at'] ?? '')) ?: $nowTs;
                $etaTs = max($nowTs + 5, $stTs + $avgSec);
                $running[] = [
                    'id' => (string) ($j['id'] ?? ''),
                    'username' => (string) ($j['username'] ?? ''),
                    'question' => (string) ($j['question'] ?? ''),
                    'priority' => (string) ($j['priority'] ?? self::PRIORITY_NORMAL),
                    'assigned_model' => (string) ($j['assigned_model'] ?? $j['model_profile'] ?? 'default'),
                    'current_tool' => $j['current_tool'] ?? null,
                    'started_at' => $j['started_at'] ?? null,
                    'estimated_completion_at' => gmdate('c', $etaTs),
                ];
            } elseif ($st === 'queued' || $st === 'interrupted') {
                $waiting[] = [
                    'id' => (string) ($j['id'] ?? ''),
                    'username' => (string) ($j['username'] ?? ''),
                    'question' => (string) ($j['question'] ?? ''),
                    'priority' => (string) ($j['priority'] ?? self::PRIORITY_NORMAL),
                    'priority_weight' => (int) ($j['priority_weight'] ?? self::priorityWeight((string) ($j['priority'] ?? self::PRIORITY_NORMAL))),
                    'assigned_model' => (string) ($j['assigned_model'] ?? $j['model_profile'] ?? 'default'),
                    'created_at' => (string) ($j['created_at'] ?? ''),
                ];
            }
        }

        usort($waiting, static fn (array $a, array $b): int => ($b['priority_weight'] <=> $a['priority_weight']) ?: strcmp($a['created_at'], $b['created_at']));
        foreach ($waiting as $idx => &$w) {
            $w['queue_position'] = $idx + 1;
            $w['estimated_completion_at'] = gmdate('c', $nowTs + (($idx + 1) * $avgSec));
        }
        unset($w);

        return [
            'running' => $running,
            'waiting' => $waiting,
            'counts' => [
                'running' => count($running),
                'waiting' => count($waiting),
                'completed' => $completed,
                'cancelled' => $cancelled,
                'failed' => $failed,
            ],
            'historical_cost' => [
                'completed_jobs' => $completed,
                'total_tokens' => $totalTokens,
                'total_cost_usd' => round($totalCost, 4),
                'avg_duration_s' => $durCount > 0 ? round(($durSumMs / $durCount) / 1000.0, 1) : 0.0,
                'by_model' => $byModel,
            ],
        ];
    }

    public function markFailed(string $jobId, string $error, bool $interrupted = false): void
    {
        $this->withLock(static function (array $jobs) use ($jobId, $error, $interrupted): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId && ($j['status'] ?? '') !== 'cancelled') {
                    $now = gmdate('c');
                    $jobs[$idx]['status'] = $interrupted ? 'interrupted' : 'failed';
                    $jobs[$idx]['error'] = $error;
                    $jobs[$idx]['updated_at'] = $now;
                    $jobs[$idx]['progress'][] = ['at' => $now, 'text' => ($interrupted ? 'Interrupted (resumable): ' : 'Failed: ').$error];
                    break;
                }
            }

            return ['jobs' => $jobs, 'result' => null];
        });
    }

    public function cancel(string $jobId, int $userId, bool $isAdmin = false): bool
    {
        return (bool) $this->withLock(static function (array $jobs) use ($jobId, $userId, $isAdmin): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId) {
                    if (! $isAdmin && (int) ($j['user_id'] ?? 0) !== $userId) {
                        return ['jobs' => $jobs, 'result' => false];
                    }
                    if (! in_array((string) ($j['status'] ?? ''), ['queued', 'running', 'interrupted'], true)) {
                        return ['jobs' => $jobs, 'result' => false];
                    }
                    $now = gmdate('c');
                    $jobs[$idx]['status'] = 'cancelled';
                    $jobs[$idx]['completed_at'] = $now;
                    $jobs[$idx]['updated_at'] = $now;
                    $jobs[$idx]['progress'][] = ['at' => $now, 'text' => 'Cancelled by user.'];

                    return ['jobs' => $jobs, 'result' => true];
                }
            }

            return ['jobs' => $jobs, 'result' => false];
        });
    }

    /** @return array<string, mixed>|null */
    public function get(string $jobId, int $userId, bool $isAdmin = false): ?array
    {
        foreach ($this->readUnsafe() as $j) {
            if (($j['id'] ?? '') === $jobId) {
                if (! $isAdmin && (int) ($j['user_id'] ?? 0) !== $userId) {
                    return null;
                }

                return $j;
            }
        }

        return null;
    }

    /** @return array<int, array<string, mixed>> */
    public function listForUser(int $userId, bool $isAdmin = false, int $limit = 25): array
    {
        $out = [];
        foreach ($this->readUnsafe() as $j) {
            if (! $isAdmin && (int) ($j['user_id'] ?? 0) !== $userId) {
                continue;
            }
            $out[] = [
                'id' => (string) ($j['id'] ?? ''),
                'question' => (string) ($j['question'] ?? ''),
                'priority' => (string) ($j['priority'] ?? self::PRIORITY_NORMAL),
                'status' => (string) ($j['status'] ?? ''),
                'progress_count' => count((array) ($j['progress'] ?? [])),
                'last_progress' => end($j['progress'])['text'] ?? '',
                'created_at' => (string) ($j['created_at'] ?? ''),
                'completed_at' => $j['completed_at'] ?? null,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public static function normalizePriority(string $priority): string
    {
        $p = strtolower(trim($priority));

        return in_array($p, [self::PRIORITY_LIVE_INCIDENT, self::PRIORITY_NORMAL, self::PRIORITY_SCHEDULED], true)
            ? $p
            : self::PRIORITY_NORMAL;
    }

    public static function priorityWeight(string $priority): int
    {
        return match ($priority) {
            self::PRIORITY_LIVE_INCIDENT => 100,
            self::PRIORITY_SCHEDULED => 10,
            default => 50,
        };
    }

    /**
     * @param callable(array<int, array<string, mixed>>): array{jobs: array<int, array<string, mixed>>, result: mixed} $fn
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->storePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $fp = @fopen($this->lockPath, 'c+');
        if ($fp !== false) {
            @flock($fp, LOCK_EX);
        }
        try {
            $jobs = $this->readUnsafe();
            $out = $fn($jobs);
            $newJobs = $out['jobs'] ?? $jobs;
            $tmp = $this->storePath.'.tmp.'.bin2hex(random_bytes(4));
            $encoded = json_encode($newJobs, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && @file_put_contents($tmp, $encoded) !== false) {
                @rename($tmp, $this->storePath);
            } else {
                @unlink($tmp);
            }

            return $out['result'] ?? null;
        } finally {
            if ($fp !== false) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
    }

    /** @return array<int, array<string, mixed>> */
    private function readUnsafe(): array
    {
        if (! is_file($this->storePath)) {
            return [];
        }
        $raw = @file_get_contents($this->storePath);
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }
}
