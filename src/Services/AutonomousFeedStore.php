<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Stores background autonomous AI investigations (from `ai:watch` alert auto-triage
 * and scheduled `ai:digest` briefings) in a shared feed viewable in `/plugin/ai`,
 * and tracks already-triaged alert IDs so `ai:watch` never duplicates work.
 */
final class AutonomousFeedStore
{
    private const MAX_ITEMS = 50;
    private readonly string $feedPath;
    private readonly string $statePath;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $dir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $dir = storage_path('app/librenms-ai');
        } else {
            $dir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai';
        }
        $this->feedPath = $dir.'/autonomous_feed.json';
        $this->statePath = $dir.'/watch_state.json';
    }

    /**
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array<string, mixed>
     */
    public function record(
        string $kind,
        string $title,
        string $markdown,
        ?int $alertId = null,
        ?int $deviceId = null,
        string $hostname = '',
        array $toolsUsed = [],
    ): array {
        $items = $this->listItems();
        $entry = [
            'id' => 'auto_'.bin2hex(random_bytes(6)),
            'kind' => in_array($kind, ['alert_triage', 'digest'], true) ? $kind : 'alert_triage',
            'title' => trim($title),
            'markdown' => $markdown,
            'alert_id' => $alertId,
            'device_id' => $deviceId,
            'hostname' => $hostname,
            'tools_count' => count($toolsUsed),
            'created_at' => gmdate('c'),
        ];

        array_unshift($items, $entry);
        if (count($items) > self::MAX_ITEMS) {
            $items = array_slice($items, 0, self::MAX_ITEMS);
        }
        $this->writeJson($this->feedPath, $items);

        return $entry;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listItems(int $limit = 30): array
    {
        $raw = $this->readJson($this->feedPath);
        if (! is_array($raw)) {
            return [];
        }

        return array_slice(array_values(array_filter($raw, 'is_array')), 0, max(1, min(self::MAX_ITEMS, $limit)));
    }

    public function hasTriagedAlert(int $alertId, string $alertTimestamp = ''): bool
    {
        $state = $this->readJson($this->statePath);
        $key = (string) $alertId;
        if (! isset($state['triaged'][$key])) {
            return false;
        }
        if ($alertTimestamp === '') {
            return true;
        }

        return (string) $state['triaged'][$key] === $alertTimestamp;
    }

    public function markAlertTriaged(int $alertId, string $alertTimestamp = ''): void
    {
        $state = $this->readJson($this->statePath);
        if (! isset($state['triaged']) || ! is_array($state['triaged'])) {
            $state['triaged'] = [];
        }
        $state['triaged'][(string) $alertId] = $alertTimestamp !== '' ? $alertTimestamp : gmdate('c');
        // Keep last 500 triaged alert keys
        if (count($state['triaged']) > 500) {
            $state['triaged'] = array_slice($state['triaged'], -500, null, true);
        }
        $this->writeJson($this->statePath, $state);
    }

    /**
     * @return array<string, mixed>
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

            return is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<mixed> $data
     */
    private function writeJson(string $path, array $data): void
    {
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($json)) {
            @file_put_contents($path, $json, LOCK_EX);
        }
    }
}
