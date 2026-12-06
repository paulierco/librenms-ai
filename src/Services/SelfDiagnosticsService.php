<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Admin-only, strictly read-only self-diagnostics tools allowing LibreNMS AI
 * to troubleshoot LibreNMS itself: pollers, slow-polling devices, MySQL/MariaDB
 * queries & table bloat, daily.sh update blockers, logs, disk space, and queues.
 */
final class SelfDiagnosticsService
{
    public function __construct(
        private readonly mixed $user = null,
    ) {
    }

    public function isAllowed(): bool
    {
        return SettingsStore::isAdminUser($this->user)
            && (bool) SettingsStore::get('enable_self_diagnostics', true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        if (! $this->isAllowed()) {
            return [];
        }

        return [
            [
                'name' => 'self_poller_health',
                'description' => 'Diagnose LibreNMS pollers, dispatcher cluster nodes, overdue/unpolled devices, and the top slowest-polling devices hurting LibreNMS performance.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Number of slowest/overdue devices to return (default 15, max 30)'],
                    ],
                ],
            ],
            [
                'name' => 'self_mysql_diagnostics',
                'description' => 'Inspect MySQL/MariaDB health for LibreNMS: active/locked queries (SHOW FULL PROCESSLIST), InnoDB buffer pool hit ratio, row lock waits, slow queries, connection usage, and the top largest/bloated LibreNMS database tables.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'self_update_and_system',
                'description' => 'Troubleshoot why LibreNMS is not updating (git dirty files blocking daily.sh, recent daily.log errors), check recent librenms.log errors, disk space (LibreNMS & RRD), PHP/CPU load, and Laravel queue/failed_jobs backlog.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'self_device_poll_profile',
                'description' => 'Profile why a specific LibreNMS device takes too long to poll: checks poll/discovery duration, port count (active/deleted/ignored), sensor count, SNMP version/max_repeaters/max_oid, and poller group.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                    ],
                ],
            ],
        ];
    }

    public static function handlesTool(string $toolName): bool
    {
        return str_starts_with($toolName, 'self_');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function callTool(string $name, array $arguments = [], int $maxChars = 14000): array
    {
        if (! $this->isAllowed()) {
            return [
                'text' => 'Access denied: LibreNMS self-diagnostics tools require Administrator privileges and must be enabled in AI Settings.',
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }

        try {
            $data = match ($name) {
                'self_poller_health' => $this->pollerHealth($arguments),
                'self_mysql_diagnostics' => $this->mysqlDiagnostics(),
                'self_update_and_system' => $this->updateAndSystem(),
                'self_device_poll_profile' => $this->devicePollProfile($arguments),
                default => ['error' => "Unknown self-diagnostics tool: {$name}"],
            };

            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $text = is_string($encoded) ? $encoded : '(empty diagnostics response)';
            $truncated = false;
            if ($maxChars > 0 && strlen($text) > $maxChars) {
                $text = substr($text, 0, $maxChars)."\n\n[Diagnostics output truncated at {$maxChars} characters]";
                $truncated = true;
            }

            return [
                'text' => $text,
                'images' => [],
                'isError' => isset($data['error']),
                'truncated' => $truncated,
            ];
        } catch (Throwable $e) {
            return [
                'text' => 'Self-diagnostics error ('.$name.'): '.$e->getMessage(),
                'images' => [],
                'isError' => true,
                'truncated' => false,
            ];
        }
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function pollerHealth(array $args): array
    {
        $limit = max(5, min(30, (int) ($args['limit'] ?? 15)));
        $now = time();

        $pollers = [];
        if (Schema::hasTable('pollers')) {
            foreach (DB::table('pollers')->orderByDesc('last_polled')->limit(30)->get() as $p) {
                $ts = $p->last_polled ? strtotime((string) $p->last_polled) : false;
                $ageSec = $ts !== false ? max(0, $now - $ts) : null;
                $pollers[] = [
                    'poller_name' => $p->poller_name,
                    'last_polled' => $p->last_polled,
                    'age_seconds' => $ageSec,
                    'stale' => $ageSec === null || $ageSec > 600,
                    'devices' => (int) ($p->devices ?? 0),
                    'time_taken' => (float) ($p->time_taken ?? 0),
                ];
            }
        }

        $clusterNodes = [];
        if (Schema::hasTable('poller_cluster')) {
            foreach (DB::table('poller_cluster')->orderByDesc('last_report')->limit(30)->get() as $n) {
                $ts = $n->last_report ? strtotime((string) $n->last_report) : false;
                $ageSec = $ts !== false ? max(0, $now - $ts) : null;
                $clusterNodes[] = [
                    'poller_name' => $n->poller_name,
                    'poller_version' => $n->poller_version ?? '',
                    'master' => (bool) ($n->master ?? false),
                    'poller_enabled' => (bool) ($n->poller_enabled ?? false),
                    'poller_workers' => (int) ($n->poller_workers ?? 0),
                    'poller_frequency' => (int) ($n->poller_frequency ?? 300),
                    'last_report' => $n->last_report,
                    'age_seconds' => $ageSec,
                    'stale' => $ageSec === null || $ageSec > 600,
                ];
            }
        }

        $stats = DB::table('devices')
            ->where('disabled', 0)
            ->selectRaw('COUNT(*) as active_devices')
            ->selectRaw('SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) as down_devices')
            ->selectRaw('SUM(CASE WHEN last_polled IS NULL OR last_polled < DATE_SUB(NOW(), INTERVAL 10 MINUTE) THEN 1 ELSE 0 END) as overdue_10m')
            ->selectRaw('ROUND(AVG(last_polled_timetaken), 2) as avg_poll_sec')
            ->selectRaw('ROUND(MAX(last_polled_timetaken), 2) as max_poll_sec')
            ->selectRaw('SUM(CASE WHEN last_polled_timetaken >= 30 THEN 1 ELSE 0 END) as slow_over_30s')
            ->first();

        $slowest = DB::table('devices')
            ->where('disabled', 0)
            ->orderByDesc('last_polled_timetaken')
            ->limit($limit)
            ->get(['device_id', 'hostname', 'os', 'status', 'last_polled', 'last_polled_timetaken', 'last_discovered_timetaken', 'poller_group'])
            ->map(static fn ($d): array => [
                'device_id' => (int) $d->device_id,
                'hostname' => (string) $d->hostname,
                'os' => (string) ($d->os ?? ''),
                'status' => (int) $d->status,
                'last_polled' => (string) ($d->last_polled ?? ''),
                'poll_sec' => round((float) ($d->last_polled_timetaken ?? 0), 2),
                'discovery_sec' => round((float) ($d->last_discovered_timetaken ?? 0), 2),
                'poller_group' => (int) ($d->poller_group ?? 0),
            ])->all();

        $overdue = DB::table('devices')
            ->where('disabled', 0)
            ->where(static function ($q): void {
                $q->whereNull('last_polled')
                    ->orWhereRaw('last_polled < DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
            })
            ->orderBy('last_polled')
            ->limit($limit)
            ->get(['device_id', 'hostname', 'os', 'status', 'last_polled', 'last_polled_timetaken', 'poller_group'])
            ->map(static fn ($d): array => [
                'device_id' => (int) $d->device_id,
                'hostname' => (string) $d->hostname,
                'os' => (string) ($d->os ?? ''),
                'status' => (int) $d->status,
                'last_polled' => (string) ($d->last_polled ?? 'never'),
                'poller_group' => (int) ($d->poller_group ?? 0),
            ])->all();

        return [
            'ok' => true,
            'fleet_summary' => $stats ? (array) $stats : [],
            'pollers' => $pollers,
            'poller_cluster' => $clusterNodes,
            'slowest_devices' => $slowest,
            'overdue_devices' => $overdue,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mysqlDiagnostics(): array
    {
        $statusMap = [];
        $wantedStatus = [
            'Threads_running', 'Threads_connected', 'Max_used_connections',
            'Slow_queries', 'Innodb_row_lock_waits', 'Innodb_row_lock_time_avg',
            'Innodb_buffer_pool_reads', 'Innodb_buffer_pool_read_requests',
            'Aborted_connects', 'Uptime', 'Questions',
        ];
        foreach (DB::select('SHOW GLOBAL STATUS') as $row) {
            $k = (string) ($row->Variable_name ?? '');
            if (in_array($k, $wantedStatus, true)) {
                $statusMap[$k] = (string) ($row->Value ?? '');
            }
        }

        $varMap = [];
        $wantedVars = [
            'version', 'innodb_buffer_pool_size', 'max_connections',
            'innodb_flush_log_at_trx_commit', 'slow_query_log', 'long_query_time',
        ];
        foreach (DB::select('SHOW GLOBAL VARIABLES') as $row) {
            $k = (string) ($row->Variable_name ?? '');
            if (in_array($k, $wantedVars, true)) {
                $varMap[$k] = (string) ($row->Value ?? '');
            }
        }

        $reads = (float) ($statusMap['Innodb_buffer_pool_reads'] ?? 0);
        $reqs = (float) ($statusMap['Innodb_buffer_pool_read_requests'] ?? 0);
        $hitRatio = $reqs > 0 ? round((1.0 - ($reads / $reqs)) * 100.0, 2) : null;

        $maxConn = (float) ($varMap['max_connections'] ?? 0);
        $curConn = (float) ($statusMap['Threads_connected'] ?? 0);
        $connPct = $maxConn > 0 ? round(($curConn / $maxConn) * 100.0, 1) : null;

        $activeQueries = [];
        foreach (DB::select('SHOW FULL PROCESSLIST') as $p) {
            $cmd = (string) ($p->Command ?? '');
            if ($cmd === 'Sleep' || $cmd === 'Daemon') {
                continue;
            }
            $sql = trim((string) ($p->Info ?? ''));
            if (stripos($sql, 'SHOW FULL PROCESSLIST') !== false) {
                continue;
            }
            $activeQueries[] = [
                'id' => (int) ($p->Id ?? 0),
                'user' => (string) ($p->User ?? ''),
                'time_sec' => (int) ($p->Time ?? 0),
                'state' => (string) ($p->State ?? ''),
                'query' => substr($sql, 0, 400),
            ];
        }
        usort($activeQueries, static fn (array $a, array $b): int => $b['time_sec'] <=> $a['time_sec']);
        $activeQueries = array_slice($activeQueries, 0, 20);

        $dbName = (string) DB::getDatabaseName();
        $largestTables = DB::select(
            'SELECT TABLE_NAME as table_name, TABLE_ROWS as approx_rows,
                    ROUND(DATA_LENGTH / 1048576, 2) as data_mb,
                    ROUND(INDEX_LENGTH / 1048576, 2) as index_mb,
                    ROUND((DATA_LENGTH + INDEX_LENGTH) / 1048576, 2) as total_mb
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = ?
             ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC
             LIMIT 15',
            [$dbName]
        );

        return [
            'ok' => true,
            'database' => $dbName,
            'derived_health' => [
                'innodb_buffer_pool_hit_ratio_pct' => $hitRatio,
                'connection_usage_pct' => $connPct,
                'innodb_buffer_pool_mb' => isset($varMap['innodb_buffer_pool_size']) ? round(((float) $varMap['innodb_buffer_pool_size']) / 1048576, 1) : null,
            ],
            'status' => $statusMap,
            'variables' => $varMap,
            'active_queries' => $activeQueries,
            'largest_tables' => array_map(static fn ($r): array => (array) $r, $largestTables),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function updateAndSystem(): array
    {
        $base = function_exists('base_path') ? base_path() : '/opt/librenms';
        $rrdDir = (string) (function_exists('config') ? config('librenms.rrd_dir', $base.'/rrd') : $base.'/rrd');

        $diskBase = $this->diskInfo($base);
        $diskRrd = ($rrdDir !== '' && is_dir($rrdDir)) ? $this->diskInfo($rrdDir) : null;

        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : null;

        $queueJobs = Schema::hasTable('jobs') ? (int) DB::table('jobs')->count() : 0;
        $failedCount = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;
        $recentFailed = [];
        if ($failedCount > 0) {
            foreach (DB::table('failed_jobs')->orderByDesc('failed_at')->limit(5)->get(['queue', 'failed_at', 'exception']) as $fj) {
                $firstLine = strtok((string) ($fj->exception ?? ''), "\n");
                $recentFailed[] = [
                    'queue' => (string) ($fj->queue ?? ''),
                    'failed_at' => (string) ($fj->failed_at ?? ''),
                    'error' => substr((string) $firstLine, 0, 260),
                ];
            }
        }

        // Read-only git / daily.sh update check
        $gitInfo = ['branch' => null, 'last_commit' => null, 'dirty_files_count' => 0, 'dirty_files_sample' => []];
        if (is_dir($base.'/.git') && function_exists('exec')) {
            $out = [];
            @exec('git -C '.escapeshellarg($base).' rev-parse --abbrev-ref HEAD 2>/dev/null', $out);
            $gitInfo['branch'] = trim((string) ($out[0] ?? '')) ?: null;

            $out2 = [];
            @exec('git -C '.escapeshellarg($base).' log -1 --format="%h %ci %s" 2>/dev/null', $out2);
            $gitInfo['last_commit'] = trim((string) ($out2[0] ?? '')) ?: null;

            $out3 = [];
            @exec('git -C '.escapeshellarg($base).' status --porcelain 2>/dev/null', $out3);
            $gitInfo['dirty_files_count'] = count($out3);
            $gitInfo['dirty_files_sample'] = array_slice($out3, 0, 15);
        }

        $dailyLog = $this->tailLines($base.'/logs/daily.log', 30);
        $lnmsErrors = $this->tailMatchingLines($base.'/logs/librenms.log', '/\.(ERROR|CRITICAL|ALERT|EMERGENCY|WARNING)|Exception/i', 25);

        return [
            'ok' => true,
            'php_version' => PHP_VERSION,
            'load_avg_1m_5m_15m' => is_array($load) ? array_map(static fn ($v): float => round((float) $v, 2), $load) : null,
            'disk_librenms' => $diskBase,
            'disk_rrd' => $diskRrd,
            'queues' => [
                'pending_jobs' => $queueJobs,
                'failed_jobs_total' => $failedCount,
                'recent_failed_jobs' => $recentFailed,
            ],
            'git_update_status' => $gitInfo,
            'daily_log_tail' => $dailyLog,
            'librenms_log_recent_errors' => $lnmsErrors,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function devicePollProfile(array $args): array
    {
        $query = Device::query();
        if (! empty($args['device_id']) && is_numeric($args['device_id'])) {
            $device = $query->where('device_id', (int) $args['device_id'])->first();
        } else {
            $host = trim((string) ($args['hostname'] ?? ''));
            $device = $host !== ''
                ? $query->where('hostname', $host)->orWhere('hostname', 'like', '%'.$host.'%')->first()
                : null;
        }

        if ($device === null) {
            return ['error' => 'Device not found.'];
        }

        $devId = (int) $device->device_id;
        $portStats = Schema::hasTable('ports')
            ? (array) DB::table('ports')
                ->where('device_id', $devId)
                ->selectRaw('COUNT(*) as total_ports')
                ->selectRaw('SUM(CASE WHEN deleted = 1 THEN 1 ELSE 0 END) as deleted_ports')
                ->selectRaw('SUM(CASE WHEN `ignore` = 1 THEN 1 ELSE 0 END) as ignored_ports')
                ->selectRaw('SUM(CASE WHEN disabled = 1 THEN 1 ELSE 0 END) as disabled_ports')
                ->first()
            : [];

        $sensorCount = Schema::hasTable('sensors')
            ? (int) DB::table('sensors')->where('device_id', $devId)->count()
            : 0;

        return [
            'ok' => true,
            'device' => [
                'device_id' => $devId,
                'hostname' => (string) $device->hostname,
                'os' => (string) ($device->os ?? ''),
                'status' => (int) ($device->status ?? 0),
                'disabled' => (bool) ($device->disabled ?? false),
                'last_polled' => (string) ($device->last_polled ?? ''),
                'last_polled_timetaken_sec' => round((float) ($device->last_polled_timetaken ?? 0), 2),
                'last_discovered' => (string) ($device->last_discovered ?? ''),
                'last_discovered_timetaken_sec' => round((float) ($device->last_discovered_timetaken ?? 0), 2),
                'poller_group' => (int) ($device->poller_group ?? 0),
                'snmpver' => (string) ($device->snmpver ?? ''),
                'timeout' => $device->timeout ?? null,
                'retries' => $device->retries ?? null,
                'max_repeaters' => $device->max_repeaters ?? null,
                'max_oid' => $device->max_oid ?? null,
            ],
            'ports_summary' => $portStats,
            'sensors_count' => $sensorCount,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function diskInfo(string $path): array
    {
        $free = @disk_free_space($path);
        $total = @disk_total_space($path);
        if ($free === false || $total === false || $total <= 0) {
            return ['path' => $path, 'error' => 'Unable to read disk space'];
        }

        return [
            'path' => $path,
            'free_gb' => round($free / 1073741824, 2),
            'total_gb' => round($total / 1073741824, 2),
            'used_pct' => round((($total - $free) / $total) * 100.0, 1),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function tailLines(string $path, int $maxLines): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            return [];
        }
        $size = filesize($path);
        if ($size === false || $size === 0) {
            return [];
        }
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return [];
        }
        $readBytes = min($size, 65536);
        fseek($fh, -$readBytes, SEEK_END);
        $chunk = (string) fread($fh, $readBytes);
        fclose($fh);

        $lines = array_values(array_filter(
            preg_split('/\r?\n/', $chunk) ?: [],
            static fn (string $l): bool => trim($l) !== ''
        ));

        return array_slice($lines, -$maxLines);
    }

    /**
     * @return array<int, string>
     */
    private function tailMatchingLines(string $path, string $regex, int $maxLines): array
    {
        $lines = $this->tailLines($path, 300);
        $matched = array_values(array_filter(
            $lines,
            static fn (string $l): bool => preg_match($regex, $l) === 1
        ));

        return array_map(
            static fn (string $l): string => substr($l, 0, 300),
            array_slice($matched, -$maxLines)
        );
    }
}
