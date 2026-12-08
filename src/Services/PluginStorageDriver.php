<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Pluggable Transactional Storage Driver for LibreNMS AI (v2.17.0).
 *
 * Supports lightweight AND enterprise multi-node deployments:
 *   - `json`   : Lightweight default (atomic flock(LOCK_EX) JSON files — small installations)
 *   - `sqlite` : Single-node transactional WAL SQLite (`storage/app/librenms-ai/state.sqlite`)
 *   - `mysql`  : Shared enterprise MySQL/MariaDB table (`ai_plugin_kv_store`, auto-created on demand)
 *   - `redis`  : Distributed queues, locks & temporary caching via Laravel Cache/Redis
 */
final class PluginStorageDriver
{
    public const DRIVER_JSON = 'json';
    public const DRIVER_SQLITE = 'sqlite';
    public const DRIVER_MYSQL = 'mysql';
    public const DRIVER_REDIS = 'redis';

    private readonly string $driver;
    private readonly string $baseDir;
    private ?PDO $sqlitePdo = null;

    public function __construct(?string $driver = null, ?string $baseDir = null)
    {
        $this->driver = self::normalizeDriver($driver ?? (string) SettingsStore::get('storage_driver', self::DRIVER_JSON));
        if ($baseDir !== null && $baseDir !== '') {
            $this->baseDir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->baseDir = storage_path('app/librenms-ai/kv_store');
        } else {
            $this->baseDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-kv';
        }
    }

    public static function normalizeDriver(string $driver): string
    {
        $d = strtolower(trim($driver));

        return in_array($d, [self::DRIVER_JSON, self::DRIVER_SQLITE, self::DRIVER_MYSQL, self::DRIVER_REDIS], true)
            ? $d
            : self::DRIVER_JSON;
    }

    public function driverName(): string
    {
        return $this->driver;
    }

    /** @return array<string, mixed>|null */
    public function get(string $namespace, string $key): ?array
    {
        $ns = self::sanitize($namespace);
        $k = self::sanitize($key);

        return match ($this->driver) {
            self::DRIVER_SQLITE => $this->sqliteGet($ns, $k),
            self::DRIVER_MYSQL => $this->mysqlGet($ns, $k),
            self::DRIVER_REDIS => $this->redisGet($ns, $k),
            default => $this->jsonGet($ns, $k),
        };
    }

    /** @param array<string, mixed> $value */
    public function put(string $namespace, string $key, array $value, ?int $ttlSeconds = null): bool
    {
        $ns = self::sanitize($namespace);
        $k = self::sanitize($key);

        return match ($this->driver) {
            self::DRIVER_SQLITE => $this->sqlitePut($ns, $k, $value, $ttlSeconds),
            self::DRIVER_MYSQL => $this->mysqlPut($ns, $k, $value, $ttlSeconds),
            self::DRIVER_REDIS => $this->redisPut($ns, $k, $value, $ttlSeconds),
            default => $this->jsonPut($ns, $k, $value, $ttlSeconds),
        };
    }

    public function delete(string $namespace, string $key): bool
    {
        $ns = self::sanitize($namespace);
        $k = self::sanitize($key);

        return match ($this->driver) {
            self::DRIVER_SQLITE => $this->sqliteDelete($ns, $k),
            self::DRIVER_MYSQL => $this->mysqlDelete($ns, $k),
            self::DRIVER_REDIS => $this->redisDelete($ns, $k),
            default => $this->jsonDelete($ns, $k),
        };
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        return [
            'driver' => $this->driver,
            'transactional' => in_array($this->driver, [self::DRIVER_SQLITE, self::DRIVER_MYSQL], true),
            'shared_multi_node' => in_array($this->driver, [self::DRIVER_MYSQL, self::DRIVER_REDIS], true),
            'sqlite_available' => class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true),
        ];
    }

    /** @return array<string, mixed>|null */
    private function jsonGet(string $ns, string $k): ?array
    {
        $path = $this->baseDir.'/'.$ns.'/'.$k.'.json';
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($dec)) {
            return null;
        }
        if (isset($dec['_expires_at']) && (int) $dec['_expires_at'] > 0 && time() > (int) $dec['_expires_at']) {
            @unlink($path);

            return null;
        }

        return is_array($dec['value'] ?? null) ? $dec['value'] : null;
    }

    /** @param array<string, mixed> $value */
    private function jsonPut(string $ns, string $k, array $value, ?int $ttlSeconds): bool
    {
        $dir = $this->baseDir.'/'.$ns;
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $path = $dir.'/'.$k.'.json';
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        $payload = [
            'value' => $value,
            'updated_at' => gmdate('c'),
            '_expires_at' => $ttlSeconds !== null && $ttlSeconds > 0 ? time() + $ttlSeconds : 0,
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($encoded) && @file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            return @rename($tmp, $path);
        }
        @unlink($tmp);

        return false;
    }

    private function jsonDelete(string $ns, string $k): bool
    {
        $path = $this->baseDir.'/'.$ns.'/'.$k.'.json';

        return is_file($path) && @unlink($path);
    }

    private function sqlite(): PDO
    {
        if ($this->sqlitePdo !== null) {
            return $this->sqlitePdo;
        }
        if (! is_dir($this->baseDir)) {
            @mkdir($this->baseDir, 0750, true);
        }
        $pdo = new PDO('sqlite:'.$this->baseDir.'/state.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS kv_store (
                namespace TEXT NOT NULL,
                item_key TEXT NOT NULL,
                payload TEXT NOT NULL,
                expires_at INTEGER NOT NULL DEFAULT 0,
                updated_at TEXT NOT NULL,
                PRIMARY KEY (namespace, item_key)
            )'
        );

        return $this->sqlitePdo = $pdo;
    }

    /** @return array<string, mixed>|null */
    private function sqliteGet(string $ns, string $k): ?array
    {
        $stmt = $this->sqlite()->prepare('SELECT payload, expires_at FROM kv_store WHERE namespace = ? AND item_key = ?');
        $stmt->execute([$ns, $k]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            return null;
        }
        if ((int) ($row['expires_at'] ?? 0) > 0 && time() > (int) $row['expires_at']) {
            $this->sqliteDelete($ns, $k);

            return null;
        }
        $dec = json_decode((string) ($row['payload'] ?? ''), true);

        return is_array($dec) ? $dec : null;
    }

    /** @param array<string, mixed> $value */
    private function sqlitePut(string $ns, string $k, array $value, ?int $ttlSeconds): bool
    {
        $pdo = $this->sqlite();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('INSERT OR REPLACE INTO kv_store (namespace, item_key, payload, expires_at, updated_at) VALUES (?, ?, ?, ?, ?)');
            $stmt->execute([
                $ns,
                $k,
                json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                $ttlSeconds !== null && $ttlSeconds > 0 ? time() + $ttlSeconds : 0,
                gmdate('c'),
            ]);
            $pdo->commit();

            return true;
        } catch (Throwable) {
            $pdo->rollBack();

            return false;
        }
    }

    private function sqliteDelete(string $ns, string $k): bool
    {
        $stmt = $this->sqlite()->prepare('DELETE FROM kv_store WHERE namespace = ? AND item_key = ?');
        $stmt->execute([$ns, $k]);

        return $stmt->rowCount() > 0;
    }

    /** @return array<string, mixed>|null */
    private function mysqlGet(string $ns, string $k): ?array
    {
        if (! class_exists(DB::class)) {
            return $this->jsonGet($ns, $k);
        }
        try {
            $row = DB::table('ai_plugin_kv_store')->where('namespace', $ns)->where('item_key', $k)->first();
            if ($row === null) {
                return null;
            }
            if ((int) ($row->expires_at ?? 0) > 0 && time() > (int) $row->expires_at) {
                $this->mysqlDelete($ns, $k);

                return null;
            }
            $dec = json_decode((string) ($row->payload ?? ''), true);

            return is_array($dec) ? $dec : null;
        } catch (Throwable) {
            return $this->jsonGet($ns, $k);
        }
    }

    /** @param array<string, mixed> $value */
    private function mysqlPut(string $ns, string $k, array $value, ?int $ttlSeconds): bool
    {
        if (! class_exists(DB::class)) {
            return $this->jsonPut($ns, $k, $value, $ttlSeconds);
        }
        try {
            DB::table('ai_plugin_kv_store')->updateOrInsert(
                ['namespace' => $ns, 'item_key' => $k],
                [
                    'payload' => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                    'expires_at' => $ttlSeconds !== null && $ttlSeconds > 0 ? time() + $ttlSeconds : 0,
                    'updated_at' => gmdate('Y-m-d H:i:s'),
                ]
            );

            return true;
        } catch (Throwable) {
            return $this->jsonPut($ns, $k, $value, $ttlSeconds);
        }
    }

    private function mysqlDelete(string $ns, string $k): bool
    {
        if (! class_exists(DB::class)) {
            return $this->jsonDelete($ns, $k);
        }
        try {
            return DB::table('ai_plugin_kv_store')->where('namespace', $ns)->where('item_key', $k)->delete() > 0;
        } catch (Throwable) {
            return $this->jsonDelete($ns, $k);
        }
    }

    /** @return array<string, mixed>|null */
    private function redisGet(string $ns, string $k): ?array
    {
        if (! class_exists(Cache::class)) {
            return $this->jsonGet($ns, $k);
        }
        try {
            $val = Cache::get("librenms_ai_kv:{$ns}:{$k}");

            return is_array($val) ? $val : null;
        } catch (Throwable) {
            return $this->jsonGet($ns, $k);
        }
    }

    /** @param array<string, mixed> $value */
    private function redisPut(string $ns, string $k, array $value, ?int $ttlSeconds): bool
    {
        if (! class_exists(Cache::class)) {
            return $this->jsonPut($ns, $k, $value, $ttlSeconds);
        }
        try {
            $ttl = $ttlSeconds !== null && $ttlSeconds > 0 ? $ttlSeconds : 86400;
            Cache::put("librenms_ai_kv:{$ns}:{$k}", $value, $ttl);

            return true;
        } catch (Throwable) {
            return $this->jsonPut($ns, $k, $value, $ttlSeconds);
        }
    }

    private function redisDelete(string $ns, string $k): bool
    {
        if (! class_exists(Cache::class)) {
            return $this->jsonDelete($ns, $k);
        }
        try {
            return (bool) Cache::forget("librenms_ai_kv:{$ns}:{$k}");
        } catch (Throwable) {
            return $this->jsonDelete($ns, $k);
        }
    }

    private static function sanitize(string $val): string
    {
        $clean = preg_replace('/[^a-zA-Z0-9._-]/', '_', trim($val)) ?: 'default';

        return substr($clean, 0, 80);
    }
}
