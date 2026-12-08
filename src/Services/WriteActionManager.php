<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Manages Read-Only vs Read-Write tool classification (explicit permission registry,
 * deny-by-default for unknown tools), atomically locked Human-in-the-Loop pending
 * approval actions (per-user, 15-minute TTL, idempotency keys), Destructive-Delete Guard,
 * and LibreNMS Eventlog audit logging.
 */
final class WriteActionManager
{
    private const TTL_SECONDS = 900; // 15 minutes

    /** Tool name fragments that always indicate a mutating/write operation. */
    private const WRITE_TOKENS = [
        'add', 'create', 'update', 'edit', 'set', 'put', 'post', 'patch',
        'delete', 'remove', 'destroy', 'purge', 'drop', 'truncate',
        'ack', 'unack', 'mute', 'unmute', 'maintenance', 'disable', 'enable',
        'pause', 'resume', 'start', 'stop', 'run', 'execute', 'trigger',
        'reload', 'sync', 'assign', 'rename', 'reset', 'clear', 'reboot',
        'write', 'save', 'modify', 'change', 'apply', 'commit', 'push',
    ];

    /** Tool name fragments considered destructive (blocked when destructive guard is on). */
    private const DESTRUCTIVE_TOKENS = [
        'delete', 'remove', 'destroy', 'purge', 'drop', 'truncate', 'reboot',
    ];

    /** Explicit read-only tool allowlist (known safe tools). */
    private const SAFE_READ_EXACT = [
        // Native LibreNMS tools (39)
        'devices_list', 'device_get', 'device_ports', 'port_get', 'ports_search',
        'alerts_get', 'alert_get_by_id', 'alert_rules_list', 'alert_rule_get',
        'logs_eventlog', 'logs_syslog', 'logs_alertlog',
        'sensors_list', 'bgp_list', 'ospf_list', 'links_list',
        'fdb_search', 'arp_search', 'vlans_list', 'nac_list',
        'device_outages', 'device_availability', 'device_maintenance_status',
        'oxidized_list', 'oxidized_config_get', 'oxidized_config_search',
        'oxidized_versions', 'oxidized_diff', 'oxidized_fleet_drift',
        'device_graph', 'port_graph', 'sensor_graph',
        'fleet_capacity_scan', 'alert_noise_audit', 'log_pattern_cluster',
        'blast_radius', 'fleet_security_scan', 'correlate_active_alerts',
        'alert_rule_coverage_gap', 'change_impact_correlation', 'client_locate', 'lan_path_trace',
        'endpoint_diagnose', 'port_deep_diagnose', 'aos_vc_diagnose', 'vlan_consistency_audit', 'storm_loop_investigate',
        'optical_predictive_analysis',
        'change_snapshot_capture', 'change_snapshot_compare', 'change_snapshot_list',
        'incident_sync_and_list', 'incident_get', 'incident_link_ticket', 'incident_shift_handover', 'incident_find_similar',
        'site_health_audit', 'stp_topology_audit', 'lacp_consistency_audit', 'mac_flapping_audit', 'poe_fleet_audit',
        // Built-in safe agent tools
        'knowledge_search_manuals', 'web_search', 'device_ssh_show',
        'memory_list', 'memory_save', 'skills_list', 'skill_get', 'discover_tools',
        'net_ping', 'net_traceroute', 'net_dns_lookup',
        // Plugin bridges (read-only + MTR trace)
        'plugin_list_installed',
        'plugin_graylog_device_logs', 'plugin_graylog_fleet_overview',
        'plugin_nautobot_device', 'plugin_nautobot_port', 'plugin_nautobot_trace_cable',
        'plugin_nautobot_lldp_cable_audit', 'plugin_nautobot_fleet_overview',
        'plugin_akvorado_top_talkers', 'plugin_akvorado_device_traffic', 'plugin_akvorado_exporter_inventory',
        'plugin_semaphore_overview', 'plugin_semaphore_task_output', 'plugin_semaphore_schedules_and_events',
        'plugin_mtr_device_history', 'plugin_mtr_fleet_overview', 'plugin_mtr_run_trace',
        'plugin_mtr_sla_report', 'plugin_mtr_mesh_matrix',
        'plugin_webssh_audit_sessions', 'plugin_webssh_snippets_and_jumps',
    ];

    /** Read-only suffixes explicitly permitted for MCP/external read tools (provided no write token is present). */
    private const SAFE_READ_SUFFIXES = [
        '_get', '_list', '_search', '_status', '_show', '_info', '_diff',
        '_versions', '_graph', '_audit', '_scan', '_cluster', '_locate',
        '_overview', '_history', '_report', '_matrix', '_correlate', '_gap',
        '_drift', '_inventory', '_sessions', '_output', '_logs', '_by_id',
        '_count', '_summary', '_health', '_stats', '_check', '_lookup',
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

    /**
     * Explicit permission check: returns true if a tool is mutating OR unknown/unclassified
     * (deny-by-default in Read-Only mode).
     */
    public static function isWriteTool(string $toolName): bool
    {
        $n = strtolower(trim($toolName));
        if ($n === '') {
            return true;
        }
        if (in_array($n, self::SAFE_READ_EXACT, true) || str_starts_with($n, 'self_')) {
            return false;
        }

        // Strip optional external MCP prefix (ext_slug__)
        $base = $n;
        if (str_starts_with($base, 'ext_') && str_contains($base, '__')) {
            $base = substr($base, strpos($base, '__') + 2);
        }

        // Any write token immediately classifies the tool as a write
        $parts = preg_split('/[^a-z0-9]+/', $base) ?: [];
        foreach ($parts as $p) {
            if (in_array($p, self::WRITE_TOKENS, true)) {
                return true;
            }
        }

        // Explicit read-only suffix registry for MCP/plugin tools; unknown tools are denied by default
        foreach (self::SAFE_READ_SUFFIXES as $suffix) {
            if (str_ends_with($base, $suffix)) {
                return false;
            }
        }

        return true;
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
     * Atomically queues a pending write action awaiting administrator confirmation,
     * deduplicating identical pending actions via an idempotency key.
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
        $idemKey = hash('sha256', $userId.'|'.$toolName.'|'.(json_encode($arguments, JSON_UNESCAPED_SLASHES) ?: ''));

        return $this->withUserLock($userId, static function (array $list) use ($userId, $toolName, $arguments, $extSlug, $extOrigTool, $now, $idemKey): array {
            $list = array_values(array_filter($list, static fn (array $a): bool => (int) ($a['expires_at'] ?? 0) > $now));

            // Idempotency: return existing pending action if identical request is already queued
            foreach ($list as $existing) {
                if (($existing['idempotency_key'] ?? '') === $idemKey && ($existing['status'] ?? '') === 'pending') {
                    return ['list' => $list, 'result' => $existing];
                }
            }

            $action = [
                'id' => 'act_'.bin2hex(random_bytes(8)),
                'idempotency_key' => $idemKey,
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

            array_unshift($list, $action);
            if (count($list) > 25) {
                $list = array_slice($list, 0, 25);
            }

            return ['list' => $list, 'result' => $action];
        });
    }

    /**
     * Atomically consumes a pending action under an exclusive file lock (`LOCK_EX`)
     * so concurrent approval requests can never execute the same action twice.
     *
     * @return array<string, mixed>|null
     */
    public function consume(int $userId, string $actionId): ?array
    {
        if ($userId <= 0 || ! preg_match('/^act_[a-f0-9]{16}$/', $actionId)) {
            return null;
        }

        $now = time();

        return $this->withUserLock($userId, static function (array $list) use ($actionId, $now): array {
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

            return ['list' => $remaining, 'result' => $found];
        });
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
            $argsPreview = mb_strcut((string) json_encode($arguments, JSON_UNESCAPED_SLASHES), 0, 220, 'UTF-8');
            $status = $ok ? 'OK' : 'FAILED';
            $msg = "LibreNMS AI write action [{$status}] by {$username}: {$toolName}({$argsPreview})";

            DB::table('eventlog')->insert([
                'device_id' => $deviceId,
                'datetime' => gmdate('Y-m-d H:i:s'),
                'message' => mb_strcut($msg, 0, 500, 'UTF-8'),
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
     * Executes a read-modify-write callback under an exclusive `flock(LOCK_EX)` lock.
     *
     * @template T
     * @param callable(array<int, array<string, mixed>>): array{list: array<int, array<string, mixed>>, result: T} $fn
     * @return T
     */
    private function withUserLock(int $userId, callable $fn): mixed
    {
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }
        $path = $this->baseDir.'/user_'.$userId.'.json';
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            $out = $fn([]);

            return $out['result'];
        }

        try {
            if (! flock($fp, LOCK_EX)) {
                $out = $fn([]);

                return $out['result'];
            }
            rewind($fp);
            $raw = stream_get_contents($fp);
            $decoded = is_string($raw) && trim($raw) !== '' ? json_decode($raw, true) : null;
            $list = is_array($decoded) ? array_values(array_filter($decoded, 'is_array')) : [];

            $out = $fn($list);
            $json = json_encode($out['list'], JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, $json);
                fflush($fp);
                @chmod($path, 0640);
            }

            return $out['result'];
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }
}
