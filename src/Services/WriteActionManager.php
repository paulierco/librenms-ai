<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Manages Read-Only vs Read-Write tool classification, Human-in-the-Loop
 * pending approval actions (per-user, 15-minute TTL), Destructive-Delete Guard,
 * and LibreNMS Eventlog audit logging.
 */
final class WriteActionManager
{
    private const TTL_SECONDS = 900; // 15 minutes

    /** Tool name fragments that indicate a mutating/write operation. */
    private const WRITE_TOKENS = [
        'add', 'create', 'update', 'edit', 'set', 'put', 'post', 'patch',
        'delete', 'remove', 'destroy', 'purge', 'drop', 'truncate',
        'ack', 'unack', 'mute', 'unmute', 'maintenance', 'disable', 'enable',
        'pause', 'resume', 'start', 'stop', 'run', 'execute', 'trigger',
        'reload', 'sync', 'assign', 'rename', 'reset', 'clear', 'reboot',
    ];

    /** Tool name fragments considered destructive (blocked when destructive guard is on). */
    private const DESTRUCTIVE_TOKENS = [
        'delete', 'remove', 'destroy', 'purge', 'drop', 'truncate', 'reboot',
    ];

    /** Known read-only tools/prefixes that should never be misclassified as writes. */
    private const SAFE_READ_EXACT = [
        'device_maintenance_status',
        'plugin_list_installed',
        'plugin_graylog_device_logs',
        'plugin_graylog_fleet_overview',
        'plugin_nautobot_device',
        'plugin_nautobot_fleet_overview',
        'plugin_akvorado_top_talkers',
        'plugin_akvorado_device_traffic',
        'plugin_semaphore_overview',
    ];

    private readonly string $baseDir;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/pending_actions');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-pending-actions';
        }
    }

    public static function isWriteTool(string $toolName): bool
    {
        $n = strtolower(trim($toolName));
        if ($n === '' || in_array($n, self::SAFE_READ_EXACT, true) || str_starts_with($n, 'self_')) {
            return false;
        }

        // Strip optional external MCP prefix (ext_slug__)
        if (str_starts_with($n, 'ext_') && str_contains($n, '__')) {
            $n = substr($n, strpos($n, '__') + 2);
        }

        $parts = preg_split('/[^a-z0-9]+/', $n) ?: [];
        foreach ($parts as $p) {
            if (in_array($p, self::WRITE_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isDestructiveTool(string $toolName): bool
    {
        $n = strtolower(trim($toolName));
        if (str_starts_with($n, 'ext_') && str_contains($n, '__')) {
            $n = substr($n, strpos($n, '__') + 2);
        }
        $parts = preg_split('/[^a-z0-9]+/', $n) ?: [];
        foreach ($parts as $p) {
            if (in_array($p, self::DESTRUCTIVE_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Filters a tool list according to access_mode, admin status, and destructive guard.
     *
     * @param array<int, array<string, mixed>> $tools
     * @return array<int, array<string, mixed>>
     */
    public static function filterToolsForPolicy(array $tools, bool $canWrite, bool $blockDestructive): array
    {
        return array_values(array_filter($tools, static function (array $t) use ($canWrite, $blockDestructive): bool {
            $name = (string) ($t['name'] ?? '');
            if (! self::isWriteTool($name)) {
                return true;
            }
            if (! $canWrite) {
                return false;
            }
            if ($blockDestructive && self::isDestructiveTool($name)) {
                return false;
            }

            return true;
        }));
    }

    /**
     * Queues a pending write action awaiting administrator confirmation.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function queue(
        int $userId,
        string $toolName,
        array $arguments,
        ?string $extSlug = null,
        ?string $extOrigTool = null,
    ): array {
        $now = time();
        $action = [
            'id' => 'act_'.bin2hex(random_bytes(8)),
            'user_id' => $userId,
            'tool' => $toolName,
            'arguments' => $arguments,
            'ext_slug' => $extSlug,
            'ext_orig_tool' => $extOrigTool,
            'is_destructive' => self::isDestructiveTool($toolName),
            'status' => 'pending',
            'created_at' => gmdate('c', $now),
            'expires_at' => $now + self::TTL_SECONDS,
        ];

        $list = $this->readUserActions($userId);
        // Prune expired actions
        $list = array_values(array_filter($list, static fn (array $a): bool => (int) ($a['expires_at'] ?? 0) > $now));
        array_unshift($list, $action);
        if (count($list) > 25) {
            $list = array_slice($list, 0, 25);
        }
        $this->writeUserActions($userId, $list);

        return $action;
    }

    /**
     * Atomically consumes a pending action if it belongs to $userId and has not expired.
     *
     * @return array<string, mixed>|null
     */
    public function consume(int $userId, string $actionId): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }

        $now = time();
        $list = $this->readUserActions($userId);
        $found = null;
        $remaining = [];

        foreach ($list as $a) {
            if (($a['id'] ?? '') === $actionId) {
                if (($a['status'] ?? '') === 'pending' && (int) ($a['expires_at'] ?? 0) >= $now) {
                    $found = $a;
                }
                continue;
            }
            if ((int) ($a['expires_at'] ?? 0) > $now) {
                $remaining[] = $a;
            }
        }

        $this->writeUserActions($userId, $remaining);

        return $found;
    }

    /**
     * Records an audit entry in LibreNMS's `eventlog` table (best effort).
     *
     * @param array<string, mixed> $arguments
     */
    public static function logAuditEvent(string $username, string $toolName, array $arguments, bool $ok): void
    {
        if (! class_exists(DB::class) || ! class_exists(Schema::class)) {
            return;
        }

        try {
            if (! Schema::hasTable('eventlog')) {
                return;
            }
            $deviceId = 0;
            if (! empty($arguments['device_id']) && is_numeric($arguments['device_id'])) {
                $deviceId = (int) $arguments['device_id'];
            }
            $argsPreview = substr((string) json_encode($arguments, JSON_UNESCAPED_SLASHES), 0, 220);
            $status = $ok ? 'OK' : 'FAILED';
            $msg = "LibreNMS AI write action [{$status}] by {$username}: {$toolName}({$argsPreview})";

            DB::table('eventlog')->insert([
                'device_id' => $deviceId,
                'datetime' => gmdate('Y-m-d H:i:s'),
                'message' => substr($msg, 0, 500),
                'type' => 'ai-plugin',
                'reference' => null,
                'username' => substr($username, 0, 64),
                'severity' => $ok ? 3 : 4,
            ]);
        } catch (Throwable) {
            // Non-fatal outside LibreNMS DB
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readUserActions(int $userId): array
    {
        $path = $this->baseDir.'/user_'.$userId.'.json';
        if (! is_file($path)) {
            return [];
        }
        try {
            $raw = file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;

            return is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function writeUserActions(int $userId, array $rows): void
    {
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }
        $json = json_encode($rows, JSON_UNESCAPED_SLASHES);
        if ($json !== false) {
            $path = $this->baseDir.'/user_'.$userId.'.json';
            @file_put_contents($path, $json, LOCK_EX);
            @chmod($path, 0640);
        }
    }
}
