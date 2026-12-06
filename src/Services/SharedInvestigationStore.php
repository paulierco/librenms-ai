<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Persists read-only shareable team Investigation Snapshots (Datadog Notebooks style)
 * under `storage/app/librenms-ai/shared/{id}.json` (zero DB migrations).
 */
final class SharedInvestigationStore
{
    private const MAX_SNAPSHOTS = 200;

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/shared');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-shared';
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function create(array $data): array
    {
        $id = 'sh_'.bin2hex(random_bytes(8));
        $title = substr(trim((string) ($data['title'] ?? 'LibreNMS AI Investigation')), 0, 180);
        if ($title === '') {
            $title = 'LibreNMS AI Investigation';
        }

        $tools = [];
        foreach ((array) ($data['tools_used'] ?? []) as $t) {
            if (is_array($t) && ! empty($t['name'])) {
                $tools[] = [
                    'name' => substr((string) $t['name'], 0, 80),
                    'duration_ms' => (int) ($t['duration_ms'] ?? 0),
                    'is_error' => ! empty($t['is_error']),
                ];
            }
        }

        $images = [];
        foreach (array_slice((array) ($data['images'] ?? []), 0, 6) as $img) {
            if (! is_array($img)) {
                continue;
            }
            $entry = [
                'tool' => substr((string) ($img['tool'] ?? 'graph'), 0, 60),
                'mimeType' => substr((string) ($img['mimeType'] ?? 'image/png'), 0, 40),
            ];
            if (! empty($img['url']) && is_string($img['url'])) {
                $entry['url'] = substr($img['url'], 0, 1000);
            }
            if (! empty($img['data']) && is_string($img['data']) && strlen($img['data']) <= 400000) {
                $entry['data'] = $img['data'];
            }
            if (isset($entry['url']) || isset($entry['data'])) {
                $images[] = $entry;
            }
        }

        $skills = array_values(array_filter(array_map(
            static fn ($s): string => substr(trim((string) $s), 0, 64),
            (array) ($data['matched_skills'] ?? [])
        )));

        $snapshot = [
            'id' => $id,
            'title' => $title,
            'question' => substr(trim((string) ($data['question'] ?? '')), 0, 2000),
            'reply' => substr(trim((string) ($data['reply'] ?? '')), 0, 60000),
            'tools_used' => array_slice($tools, 0, 40),
            'images' => $images,
            'matched_skills' => array_slice($skills, 0, 10),
            'created_by' => substr(trim((string) ($data['created_by'] ?? 'noc')), 0, 80),
            'created_by_id' => (int) ($data['created_by_id'] ?? 0),
            'created_at' => gmdate('c'),
        ];

        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }

        $path = $this->filePath($id);
        $json = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }

        $this->pruneOld();

        return $snapshot;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $id): ?array
    {
        if (! self::isValidId($id)) {
            return null;
        }
        $path = $this->filePath($id);
        if (! is_file($path)) {
            return null;
        }
        try {
            $raw = file_get_contents($path);
            if ($raw === false || trim($raw) === '') {
                return null;
            }
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? $decoded : null;
        } catch (Throwable) {
            return null;
        }
    }

    public function delete(string $id): bool
    {
        if (! self::isValidId($id)) {
            return false;
        }
        $path = $this->filePath($id);

        return is_file($path) && @unlink($path);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 30): array
    {
        if (! is_dir($this->baseDir)) {
            return [];
        }
        $files = glob($this->baseDir.'/sh_*.json') ?: [];
        usort($files, static fn (string $a, string $b): int => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));

        $out = [];
        foreach (array_slice($files, 0, max(1, $limit)) as $f) {
            try {
                $decoded = json_decode((string) file_get_contents($f), true);
                if (is_array($decoded) && ! empty($decoded['id'])) {
                    $out[] = [
                        'id' => (string) $decoded['id'],
                        'title' => (string) ($decoded['title'] ?? 'Investigation'),
                        'created_by' => (string) ($decoded['created_by'] ?? 'noc'),
                        'created_at' => (string) ($decoded['created_at'] ?? ''),
                    ];
                }
            } catch (Throwable) {
                continue;
            }
        }

        return $out;
    }

    public static function isValidId(string $id): bool
    {
        return preg_match('/^sh_[a-f0-9]{16}$/', $id) === 1;
    }

    private function filePath(string $id): string
    {
        return $this->baseDir.'/'.$id.'.json';
    }

    private function pruneOld(): void
    {
        $files = glob($this->baseDir.'/sh_*.json') ?: [];
        if (count($files) <= self::MAX_SNAPSHOTS) {
            return;
        }
        usort($files, static fn (string $a, string $b): int => (@filemtime($b) ?: 0) <=> (@filemtime($a) ?: 0));
        foreach (array_slice($files, self::MAX_SNAPSHOTS) as $old) {
            @unlink($old);
        }
    }
}
