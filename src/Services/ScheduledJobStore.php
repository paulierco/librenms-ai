<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Stores admin-defined Scheduled Custom AI Automations in
 * `storage/app/librenms-ai/schedules.json` (zero DB migrations) with a
 * self-contained 5-field cron evaluator.
 */
final class ScheduledJobStore
{
    private const MAX_JOBS = 40;

    private readonly string $filePath;

    public function __construct(?string $filePath = null)
    {
        if ($filePath !== null && $filePath !== '') {
            $this->filePath = $filePath;
        } elseif (function_exists('storage_path')) {
            $this->filePath = storage_path('app/librenms-ai/schedules.json');
        } else {
            $this->filePath = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-schedules.json';
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAll(): array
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
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        foreach ($this->listAll() as $job) {
            if (($job['id'] ?? '') === $id) {
                return $job;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function save(array $data): array
    {
        $id = trim((string) ($data['id'] ?? ''));
        if ($id === '' || ! preg_match('/^sch_[a-f0-9]{8,24}$/', $id)) {
            $id = 'sch_'.bin2hex(random_bytes(6));
        }

        $cron = trim((string) ($data['cron'] ?? '0 8 * * 1'));
        if (! self::isValidCron($cron)) {
            $cron = '0 8 * * 1';
        }

        $list = $this->listAll();
        $prev = null;
        $prevIdx = null;
        foreach ($list as $idx => $existing) {
            if (($existing['id'] ?? '') === $id) {
                $prev = $existing;
                $prevIdx = $idx;
                break;
            }
        }

        $entry = [
            'id' => $id,
            'name' => substr(trim((string) ($data['name'] ?? 'Custom AI Automation')), 0, 100) ?: 'Custom AI Automation',
            'cron' => $cron,
            'prompt' => substr(trim((string) ($data['prompt'] ?? '')), 0, 4000),
            'persona_id' => substr(trim((string) ($data['persona_id'] ?? '')), 0, 64),
            'model_profile' => substr(trim((string) ($data['model_profile'] ?? 'default')), 0, 64) ?: 'default',
            'send_webhook' => array_key_exists('send_webhook', $data) ? (bool) $data['send_webhook'] : true,
            'enabled' => array_key_exists('enabled', $data) ? (bool) $data['enabled'] : true,
            'last_run_at' => (string) ($prev['last_run_at'] ?? ''),
            'last_run_minute' => (string) ($prev['last_run_minute'] ?? ''),
            'last_status' => (string) ($prev['last_status'] ?? 'never'),
        ];

        if ($prevIdx !== null) {
            $list[$prevIdx] = $entry;
        } else {
            $list[] = $entry;
            if (count($list) > self::MAX_JOBS) {
                $list = array_slice($list, -self::MAX_JOBS);
            }
        }

        $this->writeAll($list);

        return $entry;
    }

    public function toggle(string $id, bool $enabled): bool
    {
        $list = $this->listAll();
        foreach ($list as $idx => $job) {
            if (($job['id'] ?? '') === $id) {
                $list[$idx]['enabled'] = $enabled;
                $this->writeAll($list);

                return true;
            }
        }

        return false;
    }

    public function delete(string $id): bool
    {
        $list = $this->listAll();
        $before = count($list);
        $next = array_values(array_filter($list, static fn (array $j): bool => ($j['id'] ?? '') !== $id));
        if (count($next) === $before) {
            return false;
        }
        $this->writeAll($next);

        return true;
    }

    public function markRun(string $id, string $status, ?int $timestamp = null): void
    {
        $ts = $timestamp ?? time();
        $list = $this->listAll();
        foreach ($list as $idx => $job) {
            if (($job['id'] ?? '') === $id) {
                $list[$idx]['last_run_at'] = gmdate('c', $ts);
                $list[$idx]['last_run_minute'] = date('Y-m-d H:i', $ts);
                $list[$idx]['last_status'] = substr(trim($status), 0, 120);
                $this->writeAll($list);

                return;
            }
        }
    }

    /**
     * Validates a standard 5-field cron expression: `min hour dom month dow`.
     */
    public static function isValidCron(string $expr): bool
    {
        $parts = preg_split('/\s+/', trim($expr)) ?: [];
        if (count($parts) !== 5) {
            return false;
        }
        foreach ($parts as $p) {
            if (! preg_match('/^(\*|\d+(-\d+)?)(\/\d+)?(,(\*|\d+(-\d+)?)(\/\d+)?)*$/', $p)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Pure-PHP 5-field cron matcher supporting `*`, `* /n`, `a-b`, `a-b/n`, and comma lists.
     */
    public static function isDue(string $expr, ?int $timestamp = null): bool
    {
        if (! self::isValidCron($expr)) {
            return false;
        }
        $ts = $timestamp ?? time();
        $parts = preg_split('/\s+/', trim($expr)) ?: [];

        $minute = (int) date('i', $ts);
        $hour = (int) date('G', $ts);
        $dom = (int) date('j', $ts);
        $month = (int) date('n', $ts);
        $dow = (int) date('w', $ts); // 0 = Sunday .. 6 = Saturday

        return self::fieldMatches($parts[0], $minute, 0, 59)
            && self::fieldMatches($parts[1], $hour, 0, 23)
            && self::fieldMatches($parts[2], $dom, 1, 31)
            && self::fieldMatches($parts[3], $month, 1, 12)
            && (self::fieldMatches($parts[4], $dow, 0, 7) || ($dow === 0 && self::fieldMatches($parts[4], 7, 0, 7)));
    }

    private static function fieldMatches(string $field, int $value, int $min, int $max): bool
    {
        foreach (explode(',', $field) as $segment) {
            $step = 1;
            $range = $segment;
            if (str_contains($segment, '/')) {
                [$range, $stepStr] = explode('/', $segment, 2);
                $step = max(1, (int) $stepStr);
            }

            if ($range === '*') {
                $start = $min;
                $end = $max;
            } elseif (str_contains($range, '-')) {
                [$s, $e] = explode('-', $range, 2);
                $start = max($min, (int) $s);
                $end = min($max, (int) $e);
            } else {
                $single = (int) $range;
                if ($step === 1) {
                    if ($value === $single) {
                        return true;
                    }
                    continue;
                }
                $start = $single;
                $end = $max;
            }

            if ($value >= $start && $value <= $end && (($value - $start) % $step === 0)) {
                return true;
            }
        }

        return false;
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
        $json = json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
            @chmod($this->filePath, 0640);
        }
    }
}
