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
                'persona_id' => $personaId,
                'status' => 'queued', // queued | running | completed | failed | cancelled | interrupted
                'progress' => [['at' => $now, 'text' => 'Queued for background execution (priority: '.$prio.').']],
                'reply' => null,
                'tools_used' => [],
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

    /** @param array<int, array<string, mixed>> $toolsUsed */
    public function markCompleted(string $jobId, string $reply, array $toolsUsed = []): void
    {
        $this->withLock(static function (array $jobs) use ($jobId, $reply, $toolsUsed): array {
            foreach ($jobs as $idx => $j) {
                if (($j['id'] ?? '') === $jobId && ($j['status'] ?? '') !== 'cancelled') {
                    $now = gmdate('c');
                    $jobs[$idx]['status'] = 'completed';
                    $jobs[$idx]['reply'] = $reply;
                    $jobs[$idx]['tools_used'] = $toolsUsed;
                    $jobs[$idx]['completed_at'] = $now;
                    $jobs[$idx]['updated_at'] = $now;
                    $jobs[$idx]['progress'][] = ['at' => $now, 'text' => 'Investigation completed.'];
                    break;
                }
            }

            return ['jobs' => $jobs, 'result' => null];
        });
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
