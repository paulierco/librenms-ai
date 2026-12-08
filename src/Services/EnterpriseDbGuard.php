<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Enterprise Performance & Database Guard for 10,000+ Device LibreNMS Fleets (v2.17.0).
 *
 * Provides:
 *   - SQL execution timeouts (MySQL max_execution_time / MariaDB max_statement_time)
 *   - Optional read-replica connection routing (`db_read_connection`)
 *   - Cached database schema discovery (eliminates repeated INFORMATION_SCHEMA queries)
 *   - Bounded historical log lookback windows (prevents full-table log scans)
 *   - Standardized fleet pagination (`limit` + `offset`)
 *   - Query-result & static inventory/topology caching (Redis/Laravel Cache with static fallback)
 *   - Smart switch configuration section excerpting (avoids dumping 1,500-line configs to LLM)
 *   - AI-plugin SQL query monitoring telemetry
 */
final class EnterpriseDbGuard
{
    public const DEFAULT_SQL_TIMEOUT_SEC = 10;
    public const MAX_LOG_HOURS = 168; // 7 days hard bound

    /** @var array<string, bool> */
    private static array $tableExistsCache = [];

    /** @var array<string, array{expires: float, value: mixed}> */
    private static array $memoryCache = [];

    /** @var array{queries: int, total_ms: int, slow_queries: int, slowest_ms: int, slowest_label: string} */
    private static array $telemetry = [
        'queries' => 0,
        'total_ms' => 0,
        'slow_queries' => 0,
        'slowest_ms' => 0,
        'slowest_label' => '',
    ];

    /**
     * Returns the DB connection to use for read-only AI investigations (read replica if configured).
     *
     * @return mixed
     */
    public static function readConnection(?string $overrideConnection = null)
    {
        $connName = trim((string) ($overrideConnection ?? SettingsStore::get('db_read_connection', '')));
        if ($connName !== '' && class_exists(DB::class)) {
            try {
                return DB::connection($connName);
            } catch (Throwable) {
                // Fall back to default LibreNMS DB connection
            }
        }

        return DB::connection();
    }

    /**
     * Enforces a per-session SQL query timeout (MySQL/MariaDB) before running an expensive fleet query.
     */
    public static function applyQueryTimeout(int $timeoutSeconds = self::DEFAULT_SQL_TIMEOUT_SEC, ?string $connection = null): bool
    {
        $sec = max(2, min(60, $timeoutSeconds));
        $ms = $sec * 1000;
        if (! class_exists(DB::class)) {
            return false;
        }
        try {
            $conn = self::readConnection($connection);
            // Try MySQL 5.7+/8.0 syntax first, then MariaDB syntax
            try {
                $conn->statement("SET SESSION max_execution_time = {$ms}");

                return true;
            } catch (Throwable) {
                $conn->statement("SET SESSION max_statement_time = {$sec}");

                return true;
            }
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Cached `Schema::hasTable()` wrapper so AI tools never spam INFORMATION_SCHEMA.
     */
    public static function hasTable(string $table, ?string $connection = null): bool
    {
        $key = ($connection ?? 'default').'|'.$table;
        if (array_key_exists($key, self::$tableExistsCache)) {
            return self::$tableExistsCache[$key];
        }
        if (! class_exists(Schema::class)) {
            return false;
        }
        try {
            $exists = $connection !== null && $connection !== ''
                ? Schema::connection($connection)->hasTable($table)
                : Schema::hasTable($table);

            return self::$tableExistsCache[$key] = (bool) $exists;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Bounds historical log queries to prevent full-table scans on 10,000+ device syslog/eventlog tables.
     */
    public static function clampLogHours(int $requestedHours, int $maxHours = self::MAX_LOG_HOURS): int
    {
        return max(1, min($maxHours, $requestedHours));
    }

    /**
     * Normalizes fleet pagination parameters (`limit` and `offset`).
     *
     * @param array<string, mixed> $args
     * @return array{limit: int, offset: int}
     */
    public static function normalizePagination(array $args, int $defaultLimit = 50, int $maxLimit = 200): array
    {
        $limit = max(1, min($maxLimit, (int) ($args['limit'] ?? $defaultLimit)));
        $offset = max(0, min(50000, (int) ($args['offset'] ?? 0)));

        return ['limit' => $limit, 'offset' => $offset];
    }

    /**
     * Caches static inventory/topology or expensive query results via Laravel Cache (Redis/file)
     * with automatic in-memory fallback.
     *
     * @template T
     * @param callable(): T $compute
     * @return T
     */
    public static function remember(string $key, int $ttlSeconds, callable $compute): mixed
    {
        $cacheKey = 'librenms_ai_v1_'.sha1($key);
        $ttl = max(5, min(3600, $ttlSeconds));

        if (isset(self::$memoryCache[$cacheKey]) && self::$memoryCache[$cacheKey]['expires'] > microtime(true)) {
            return self::$memoryCache[$cacheKey]['value'];
        }

        if (class_exists(Cache::class)) {
            try {
                $hit = Cache::get($cacheKey);
                if ($hit !== null) {
                    self::$memoryCache[$cacheKey] = ['expires' => microtime(true) + $ttl, 'value' => $hit];

                    return $hit;
                }
            } catch (Throwable) {
                // Fall through to compute
            }
        }

        $value = $compute();
        self::$memoryCache[$cacheKey] = ['expires' => microtime(true) + $ttl, 'value' => $value];
        if (count(self::$memoryCache) > 200) {
            self::$memoryCache = array_slice(self::$memoryCache, -100, null, true);
        }

        if (class_exists(Cache::class)) {
            try {
                Cache::put($cacheKey, $value, $ttl);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return $value;
    }

    /**
     * Wraps a DB query callback with SQL telemetry monitoring (counts, duration, slow queries).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public static function monitored(string $label, callable $fn): mixed
    {
        $t0 = microtime(true);
        try {
            return $fn();
        } finally {
            $ms = (int) round((microtime(true) - $t0) * 1000);
            self::$telemetry['queries']++;
            self::$telemetry['total_ms'] += $ms;
            if ($ms >= 1000) {
                self::$telemetry['slow_queries']++;
            }
            if ($ms > self::$telemetry['slowest_ms'] || self::$telemetry['slowest_label'] === '') {
                self::$telemetry['slowest_ms'] = $ms;
                self::$telemetry['slowest_label'] = $label;
            }
        }
    }

    /** @return array{queries: int, total_ms: int, slow_queries: int, slowest_ms: int, slowest_label: string} */
    public static function metrics(): array
    {
        return self::$telemetry;
    }

    public static function resetMetrics(): void
    {
        self::$telemetry = ['queries' => 0, 'total_ms' => 0, 'slow_queries' => 0, 'slowest_ms' => 0, 'slowest_label' => ''];
        self::$memoryCache = [];
    }

    /**
     * Extracts relevant sections from a large switch/router running configuration instead of
     * sending thousands of irrelevant lines to the LLM.
     *
     * @return array{excerpt: string, total_lines: int, returned_lines: int, filtered: bool}
     */
    public static function smartConfigExcerpt(string $config, string $focus = '', int $maxChars = 6000): array
    {
        $lines = preg_split('/\r?\n/', $config) ?: [];
        $totalLines = count($lines);
        $focusClean = strtolower(trim($focus));

        if ($focusClean === '' && strlen($config) <= $maxChars) {
            return [
                'excerpt' => $config,
                'total_lines' => $totalLines,
                'returned_lines' => $totalLines,
                'filtered' => false,
            ];
        }

        $selected = [];
        if ($focusClean !== '') {
            $terms = array_values(array_filter(preg_split('/[\s,|]+/', $focusClean) ?: [], static fn (string $t): bool => strlen($t) >= 2));
            foreach ($lines as $idx => $line) {
                $l = strtolower($line);
                $matched = false;
                foreach ($terms as $t) {
                    if (str_contains($l, $t)) {
                        $matched = true;
                        break;
                    }
                }
                if ($matched) {
                    $start = max(0, $idx - 1);
                    $end = min($totalLines - 1, $idx + 3);
                    for ($i = $start; $i <= $end; $i++) {
                        $selected[$i] = $lines[$i];
                    }
                }
            }
        }

        if ($selected === []) {
            // Prioritize key operational sections (system, vlan, lag/lacp, bgp, ospf, aaa/radius, ntp, snmp, syslog)
            $importantPattern = '/^\s*(system|hostname|vlan|linkagg|lacp|interface|port-channel|router\s+(?:bgp|ospf)|ip\s+route|ntp|sntp|snmp|aaa|radius|tacacs|swlog|logging|unp|virtual-chassis|vfl)\b/i';
            foreach ($lines as $idx => $line) {
                if (preg_match($importantPattern, $line) === 1) {
                    $selected[$idx] = $line;
                }
            }
        }

        if ($selected === []) {
            $selected = array_slice($lines, 0, 120, true);
        }

        ksort($selected);
        $out = '';
        $returned = 0;
        foreach ($selected as $lineNo => $line) {
            $entry = ($lineNo + 1).': '.$line."\n";
            if (strlen($out) + strlen($entry) > $maxChars) {
                $out .= "...[config excerpt capped at {$maxChars} chars out of {$totalLines} total lines; specify a section/focus filter or use oxidized_config_search]";
                break;
            }
            $out .= $entry;
            $returned++;
        }

        return [
            'excerpt' => trim($out),
            'total_lines' => $totalLines,
            'returned_lines' => $returned,
            'filtered' => true,
        ];
    }
}
