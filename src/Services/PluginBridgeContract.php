<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Standardized Plugin Bridge Contract v2.0 (v2.16.0 — Section 7).
 *
 * Enforces a uniform specification across all LibreNMS plugin bridges
 * (Graylog, Nautobot, Akvorado Flow, Semaphore, MTR, WebSSH, and auto-discovered bridges):
 *   1. Bridge version & capabilities
 *   2. Explicit input & output schemas
 *   3. Explicit RBAC permissions
 *   4. Read/write classification
 *   5. Connection health & latency telemetry
 *   6. Data freshness timestamps
 *   7. Per-bridge timeouts
 *   8. Standardized pagination helper
 *   9. UTF-8/JSON-safe result-size limits
 */
final class PluginBridgeContract
{
    public const CONTRACT_VERSION = '2.0';
    public const DEFAULT_TIMEOUT_SECONDS = 15;
    public const DEFAULT_RESULT_SIZE_LIMIT = 14000;

    /** @var array<string, array<string, mixed>> */
    private const BRIDGE_SPECS = [
        PluginBridgeManager::BRIDGE_GRAYLOG => [
            'bridge_version' => '2.0',
            'capabilities' => ['logs', 'search', 'error_leaderboards', 'silent_loggers'],
            'access_mode' => 'read',
            'required_permissions' => ['device.read', 'plugin.graylog.read'],
            'timeout_seconds' => 15,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
        PluginBridgeManager::BRIDGE_NAUTOBOT => [
            'bridge_version' => '2.0',
            'capabilities' => ['topology', 'source_of_truth', 'cables', 'circuits', 'drift_audit'],
            'access_mode' => 'read',
            'required_permissions' => ['device.read', 'plugin.nautobot.read'],
            'timeout_seconds' => 20,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
        PluginBridgeManager::BRIDGE_AKVORADO => [
            'bridge_version' => '2.0',
            'capabilities' => ['traffic', 'netflow', 'top_talkers', 'lag_comparison', 'exporters'],
            'access_mode' => 'read',
            'required_permissions' => ['device.read', 'plugin.akvorado.read'],
            'timeout_seconds' => 20,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
        PluginBridgeManager::BRIDGE_SEMAPHORE => [
            'bridge_version' => '2.0',
            'capabilities' => ['changes', 'ansible', 'templates', 'task_logs', 'schedules'],
            'access_mode' => 'read',
            'required_permissions' => ['plugin.semaphore.read'],
            'timeout_seconds' => 15,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
        PluginBridgeManager::BRIDGE_MTR => [
            'bridge_version' => '2.0',
            'capabilities' => ['network_paths', 'latency', 'packet_loss', 'sla_reports', 'mesh', 'route_flips'],
            'access_mode' => 'read',
            'required_permissions' => ['device.read', 'plugin.mtr.read'],
            'timeout_seconds' => 30,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
        PluginBridgeManager::BRIDGE_WEBSSH => [
            'bridge_version' => '2.0',
            'capabilities' => ['live_cli', 'audit_sessions', 'transcripts', 'snippets', 'jump_hosts'],
            'access_mode' => 'read',
            'required_permissions' => ['plugin.webssh.read'],
            'timeout_seconds' => 15,
            'result_size_limit_bytes' => 14000,
            'supports_pagination' => true,
        ],
    ];

    /**
     * Returns standardized contract metadata for a discovered bridge.
     *
     * @param array<int, string> $tools
     * @return array<string, mixed>
     */
    public static function describeBridge(string $bridgeKey, bool $enabled, array $tools): array
    {
        $spec = self::BRIDGE_SPECS[$bridgeKey] ?? [
            'bridge_version' => self::CONTRACT_VERSION,
            'capabilities' => ['dynamic_plugin'],
            'access_mode' => 'read',
            'required_permissions' => ['plugin.'.$bridgeKey.'.read'],
            'timeout_seconds' => self::DEFAULT_TIMEOUT_SECONDS,
            'result_size_limit_bytes' => self::DEFAULT_RESULT_SIZE_LIMIT,
            'supports_pagination' => false,
        ];

        $hasWrite = false;
        foreach ($tools as $t) {
            if (WriteActionManager::isWriteTool($t)) {
                $hasWrite = true;
                break;
            }
        }

        return [
            'contract_version' => self::CONTRACT_VERSION,
            'bridge_version' => (string) $spec['bridge_version'],
            'capabilities' => (array) $spec['capabilities'],
            'access_mode' => $hasWrite ? 'read_write' : (string) $spec['access_mode'],
            'required_permissions' => (array) $spec['required_permissions'],
            'timeout_seconds' => (int) $spec['timeout_seconds'],
            'result_size_limit_bytes' => (int) $spec['result_size_limit_bytes'],
            'supports_pagination' => (bool) $spec['supports_pagination'],
            'health' => [
                'status' => $enabled ? 'healthy' : 'unavailable',
                'checked_at' => gmdate('c'),
            ],
        ];
    }

    /**
     * Decorates a bridge tool definition with standardized contract metadata and outputSchema.
     *
     * @param array<string, mixed> $tool
     * @return array<string, mixed>
     */
    public static function decorateToolSchema(array $tool, string $bridgeKey): array
    {
        $spec = self::BRIDGE_SPECS[$bridgeKey] ?? [
            'bridge_version' => self::CONTRACT_VERSION,
            'capabilities' => ['dynamic_plugin'],
            'access_mode' => 'read',
            'required_permissions' => ['plugin.'.$bridgeKey.'.read'],
            'timeout_seconds' => self::DEFAULT_TIMEOUT_SECONDS,
            'result_size_limit_bytes' => self::DEFAULT_RESULT_SIZE_LIMIT,
            'supports_pagination' => false,
        ];

        $toolName = (string) ($tool['name'] ?? '');
        $isWrite = $toolName !== '' && WriteActionManager::isWriteTool($toolName);

        if (! isset($tool['outputSchema'])) {
            $tool['outputSchema'] = [
                'type' => 'object',
                'properties' => [
                    'ok' => ['type' => 'boolean'],
                    '_bridge' => ['type' => 'object'],
                    '_health' => ['type' => 'object'],
                    '_freshness' => ['type' => 'object'],
                    '_pagination' => ['type' => 'object'],
                ],
            ];
        }

        $tool['x_bridge_contract'] = [
            'contract_version' => self::CONTRACT_VERSION,
            'bridge' => $bridgeKey,
            'bridge_version' => (string) $spec['bridge_version'],
            'capabilities' => (array) $spec['capabilities'],
            'access_mode' => $isWrite ? 'write' : 'read',
            'required_permissions' => (array) $spec['required_permissions'],
            'timeout_seconds' => (int) $spec['timeout_seconds'],
            'result_size_limit_bytes' => (int) $spec['result_size_limit_bytes'],
            'supports_pagination' => (bool) $spec['supports_pagination'],
        ];

        return $tool;
    }

    /**
     * Infers the bridge key from a canonical `plugin_<bridge>_...` tool name.
     */
    public static function bridgeKeyForTool(string $toolName): string
    {
        $n = strtolower($toolName);

        return match (true) {
            str_starts_with($n, 'plugin_graylog_') => PluginBridgeManager::BRIDGE_GRAYLOG,
            str_starts_with($n, 'plugin_nautobot_') => PluginBridgeManager::BRIDGE_NAUTOBOT,
            str_starts_with($n, 'plugin_akvorado_') => PluginBridgeManager::BRIDGE_AKVORADO,
            str_starts_with($n, 'plugin_semaphore_') => PluginBridgeManager::BRIDGE_SEMAPHORE,
            str_starts_with($n, 'plugin_mtr_') => PluginBridgeManager::BRIDGE_MTR,
            str_starts_with($n, 'plugin_webssh_') => PluginBridgeManager::BRIDGE_WEBSSH,
            default => 'dynamic',
        };
    }

    /**
     * Standardized pagination helper for list responses.
     *
     * @param array<int, mixed> $items
     * @return array{items: array<int, mixed>, pagination: array{limit: int, offset: int, returned: int, total: int, has_more: bool}}
     */
    public static function paginate(array $items, int $limit = 30, int $offset = 0): array
    {
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $total = count($items);
        $slice = array_slice(array_values($items), $offset, $limit);

        return [
            'items' => $slice,
            'pagination' => [
                'limit' => $limit,
                'offset' => $offset,
                'returned' => count($slice),
                'total' => $total,
                'has_more' => ($offset + count($slice)) < $total,
            ],
        ];
    }

    /**
     * Wraps a bridge response payload with standardized health, freshness, contract,
     * and UTF-8/JSON-safe result-size enforcement.
     *
     * @param array<string, mixed> $payload
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public static function wrapResponse(
        string $bridgeKey,
        string $toolName,
        array $payload,
        float $startedAt,
        int $maxBytes = self::DEFAULT_RESULT_SIZE_LIMIT
    ): array {
        $spec = self::BRIDGE_SPECS[$bridgeKey] ?? [
            'bridge_version' => self::CONTRACT_VERSION,
            'timeout_seconds' => self::DEFAULT_TIMEOUT_SECONDS,
            'result_size_limit_bytes' => self::DEFAULT_RESULT_SIZE_LIMIT,
        ];
        $effectiveMax = $maxBytes > 0 ? min($maxBytes, (int) ($spec['result_size_limit_bytes'] ?? self::DEFAULT_RESULT_SIZE_LIMIT)) : self::DEFAULT_RESULT_SIZE_LIMIT;
        $latencyMs = max(0, (int) round((microtime(true) - $startedAt) * 1000));
        $isError = isset($payload['error']) && empty($payload['ok']);
        $now = gmdate('c');

        $envelope = $payload;
        $envelope['_bridge'] = [
            'contract_version' => self::CONTRACT_VERSION,
            'bridge' => $bridgeKey,
            'tool' => $toolName,
            'access_mode' => WriteActionManager::isWriteTool($toolName) ? 'write' : 'read',
            'timeout_seconds' => (int) ($spec['timeout_seconds'] ?? self::DEFAULT_TIMEOUT_SECONDS),
            'result_size_limit_bytes' => $effectiveMax,
        ];
        $envelope['_health'] = [
            'status' => $isError ? 'degraded' : 'healthy',
            'latency_ms' => $latencyMs,
            'checked_at' => $now,
        ];
        $envelope['_freshness'] = [
            'fetched_at' => $now,
            'age_seconds' => 0,
            'source' => ! empty($payload['cached']) ? 'cache' : 'live',
        ];

        $text = json_encode($envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $truncated = false;
        if (strlen($text) > $effectiveMax) {
            $truncated = true;
            $trimmed = NativeLibreNmsToolset::truncateArrayForBudget($envelope, $effectiveMax);
            $reEncoded = json_encode($trimmed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (! is_string($reEncoded) || strlen($reEncoded) > $effectiveMax) {
                // Progressively shrink list payloads while preserving _bridge/_health/_freshness as valid JSON
                foreach ([4, 2, 1] as $keep) {
                    $compact = $trimmed;
                    foreach ($compact as $k => $v) {
                        if (! str_starts_with((string) $k, '_') && is_array($v) && count($v) > $keep) {
                            $compact[$k] = array_slice($v, 0, $keep);
                        }
                    }
                    $try = json_encode($compact, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    if (is_string($try) && strlen($try) <= $effectiveMax) {
                        $reEncoded = $try;
                        break;
                    }
                }
            }
            $text = (is_string($reEncoded) && strlen($reEncoded) <= $effectiveMax)
                ? $reEncoded
                : (mb_strcut($text, 0, max(200, $effectiveMax - 48), 'UTF-8')."\n...[truncated at {$effectiveMax} bytes]");
        }

        return [
            'text' => $text,
            'images' => [],
            'isError' => $isError,
            'truncated' => $truncated,
        ];
    }
}
