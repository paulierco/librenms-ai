<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Device;
use App\Models\Plugin;
use App\Models\Port;
use Illuminate\Http\Request;
use Throwable;

/**
 * Automatically discovers installed & enabled LibreNMS plugins at runtime and
 * exposes strictly read-only bridge tools to the AI agent, reusing each
 * plugin's existing configuration and credentials with zero hard dependencies.
 */
final class PluginBridgeManager
{
    public const BRIDGE_GRAYLOG = 'graylog';
    public const BRIDGE_NAUTOBOT = 'nautobot';
    public const BRIDGE_AKVORADO = 'akvorado-flow';
    public const BRIDGE_SEMAPHORE = 'semaphore';
    public const BRIDGE_MTR = 'mtr';
    public const BRIDGE_WEBSSH = 'webssh';

    public function __construct(
        private readonly mixed $user = null,
    ) {
    }

    /**
     * Discovers all active LibreNMS plugins and which AI read-only bridges are available.
     *
     * @return array{
     *   active_plugins: array<int, string>,
     *   bridges: array<string, array{enabled: bool, label: string, description: string, tools: array<int, string>}>
     * }
     */
    public function discover(): array
    {
        $activePlugins = $this->getActivePluginNames();

        $bridges = [
            self::BRIDGE_GRAYLOG => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_GRAYLOG, 'LibreNMS\\Plugins\\Graylog\\Services\\GraylogDataService', $activePlugins),
                'label' => 'Graylog',
                'description' => 'Search device logs, error leaderboards, silent loggers & Graylog events',
                'tools' => ['plugin_graylog_device_logs', 'plugin_graylog_fleet_overview'],
            ],
            self::BRIDGE_NAUTOBOT => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_NAUTOBOT, 'LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService', $activePlugins),
                'label' => 'Nautobot',
                'description' => 'Inspect Source-of-Truth device & port details, physical cable traces, LLDP-to-cable audits, circuits & drift',
                'tools' => ['plugin_nautobot_device', 'plugin_nautobot_port', 'plugin_nautobot_trace_cable', 'plugin_nautobot_lldp_cable_audit', 'plugin_nautobot_fleet_overview'],
            ],
            self::BRIDGE_AKVORADO => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_AKVORADO, 'LibreNMS\\Plugins\\AkvoradoFlow\\Services\\GlobalTrafficService', $activePlugins),
                'label' => 'Akvorado Flow',
                'description' => 'Query NetFlow/sFlow top talkers, per-device/port traffic (with LAG & period comparison) & exporter inventory',
                'tools' => ['plugin_akvorado_top_talkers', 'plugin_akvorado_device_traffic', 'plugin_akvorado_exporter_inventory'],
            ],
            self::BRIDGE_SEMAPHORE => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_SEMAPHORE, 'LibreNMS\\Plugins\\Semaphore\\Services\\SemaphoreClient', $activePlugins),
                'label' => 'Semaphore',
                'description' => 'Read Ansible projects, templates, task execution logs/stdout, schedules & recent events',
                'tools' => ['plugin_semaphore_overview', 'plugin_semaphore_task_output', 'plugin_semaphore_schedules_and_events'],
            ],
            self::BRIDGE_MTR => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_MTR, 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService', $activePlugins),
                'label' => 'MTR Path & Latency',
                'description' => 'Query enriched MTR hop-by-hop snapshots, fleet path health & run live MTR traces via configured vantages',
                'tools' => ['plugin_mtr_device_history', 'plugin_mtr_fleet_overview', 'plugin_mtr_run_trace'],
            ],
            self::BRIDGE_WEBSSH => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_WEBSSH, 'LibreNMS\\Plugins\\WebSsh\\Services\\AuditLogReader', $activePlugins),
                'label' => 'WebSSH',
                'description' => 'Inspect recorded WebSSH audit sessions/transcripts, OS command snippets & configured jump hosts',
                'tools' => ['plugin_webssh_audit_sessions', 'plugin_webssh_snippets_and_jumps'],
            ],
        ];

        // Dynamic auto-discovery for any other active LibreNMS plugin implementing Services\AiToolBridge
        $otherActive = [];
        foreach ($activePlugins as $pName) {
            if ($pName === 'ai' || isset($bridges[$pName])) {
                continue;
            }
            $dynClass = $this->findDynamicBridgeClass($pName);
            if ($dynClass !== null) {
                $dynTools = [];
                try {
                    /** @var object $inst */
                    $inst = new $dynClass($this->user);
                    foreach ((array) $inst->listTools() as $dt) {
                        if (is_array($dt) && ! empty($dt['name'])) {
                            $dynTools[] = (string) $dt['name'];
                        }
                    }
                } catch (Throwable) {
                    // Non-fatal
                }
                $enabledMap = SettingsStore::get('enabled_bridges', []);
                $isEn = ! (is_array($enabledMap) && array_key_exists($pName, $enabledMap) && ! $enabledMap[$pName]);
                $bridges[$pName] = [
                    'enabled' => $isEn && $dynTools !== [],
                    'label' => ucwords(str_replace(['-', '_'], ' ', $pName)).' (Auto)',
                    'description' => 'Auto-discovered plugin bridge via '.$dynClass,
                    'tools' => $dynTools,
                    'dynamic_class' => $dynClass,
                ];
            } else {
                $otherActive[] = $pName;
            }
        }

        return [
            'active_plugins' => $activePlugins,
            'bridges' => $bridges,
            'other_active_plugins' => $otherActive,
        ];
    }

    /**
     * Returns MCP-compatible tool definitions for all currently available plugin bridges.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listTools(): array
    {
        $discovery = $this->discover();
        $bridges = $discovery['bridges'];

        $tools = [
            [
                'name' => 'plugin_list_installed',
                'description' => 'List all installed and enabled LibreNMS plugins and which live plugin data bridges (Graylog, Nautobot, Akvorado, Semaphore, MTR, WebSSH, and auto-discovered bridges) are active.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
        ];

        if ($bridges[self::BRIDGE_GRAYLOG]['enabled']) {
            $tools[] = [
                'name' => 'plugin_graylog_device_logs',
                'description' => 'Search Graylog logs for a specific LibreNMS device using the installed Graylog plugin. Supports optional Lucene query, syslog severity level (0=emerg..7=debug, e.g. 3 for errors+), and time range.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                        'q' => ['type' => 'string', 'description' => 'Optional Lucene search filter (e.g. "BGP OR down")'],
                        'max_level' => ['type' => 'integer', 'description' => 'Optional max syslog severity level (0=emerg, 3=err, 4=warn, 6=info)'],
                        'range_seconds' => ['type' => 'integer', 'description' => 'Lookback window in seconds (default 3600, max 604800)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max log rows to return (default 30, max 100)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_graylog_fleet_overview',
                'description' => 'Get Graylog fleet overview across authorized LibreNMS devices: top noisy devices, error leaderboard, silent devices sending 0 logs, streams, and recent Graylog events.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'range_seconds' => ['type' => 'integer', 'description' => 'Lookback window in seconds (default 3600)'],
                    ],
                ],
            ];
        }

        if ($bridges[self::BRIDGE_NAUTOBOT]['enabled']) {
            $tools[] = [
                'name' => 'plugin_nautobot_device',
                'description' => 'Fetch Nautobot Source-of-Truth data for a LibreNMS device via the Nautobot plugin: site/location, rack, role, tenant, status, interfaces, cables, circuits, contacts, custom fields, and config drift.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_nautobot_fleet_overview',
                'description' => 'Get Nautobot fleet overview and LibreNMS-to-Nautobot sync/drift summary via the Nautobot plugin.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ];
            $tools[] = [
                'name' => 'plugin_nautobot_port',
                'description' => 'Inspect Nautobot Source-of-Truth interface details, cable termination, circuit, and port-level drift for a specific LibreNMS port.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname'],
                        'port_id' => ['type' => 'integer', 'description' => 'LibreNMS port_id'],
                        'ifname' => ['type' => 'string', 'description' => 'Interface name (if port_id not known)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_nautobot_trace_cable',
                'description' => 'Trace the full physical cable path (patch panels, front/rear ports, remote device) for a Nautobot interface UUID.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'interface_id' => ['type' => 'string', 'description' => 'Nautobot interface UUID (obtained from plugin_nautobot_device or plugin_nautobot_port)'],
                    ],
                    'required' => ['interface_id'],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_nautobot_lldp_cable_audit',
                'description' => 'Compare live LibreNMS LLDP neighbors against documented Nautobot cables for a device to detect missing or mismatched physical cabling.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname'],
                    ],
                ],
            ];
        }

        if ($bridges[self::BRIDGE_AKVORADO]['enabled']) {
            $tools[] = [
                'name' => 'plugin_akvorado_top_talkers',
                'description' => 'Query global NetFlow/sFlow top talkers via the Akvorado Flow plugin (bandwidth/packet spikes by SrcAddr, DstAddr, SrcAS, DstAS, Proto, etc.).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'minutes' => ['type' => 'integer', 'description' => 'Lookback minutes (default 30, max 1440)'],
                        'metric' => ['type' => 'string', 'description' => 'Metric: l3bps (default) or pps'],
                        'dimension' => ['type' => 'string', 'description' => 'Dimension: SrcAddr (default), DstAddr, SrcAS, DstAS, Proto, InIfName, OutIfName'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_akvorado_device_traffic',
                'description' => 'Query NetFlow/sFlow traffic breakdown for a specific LibreNMS device (and optional port) via the Akvorado Flow plugin.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                        'port_id' => ['type' => 'integer', 'description' => 'Optional LibreNMS port_id'],
                        'minutes' => ['type' => 'integer', 'description' => 'Lookback minutes (default 30)'],
                        'dimension' => ['type' => 'string', 'description' => 'Dimension: SrcAddr (default), DstAddr, SrcAS, DstAS, Proto'],
                        'include_lag_members' => ['type' => 'boolean', 'description' => 'Include LAG member interfaces (default false)'],
                        'compare_previous' => ['type' => 'boolean', 'description' => 'Compare against the previous equal time window (default false)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_akvorado_exporter_inventory',
                'description' => 'Audit Akvorado NetFlow/sFlow/IPFIX exporter inventory: list known/mapped exporters vs actively observed exporter IP addresses to detect silent or unmapped flow exporters.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ];
        }

        if ($bridges[self::BRIDGE_SEMAPHORE]['enabled']) {
            $tools[] = [
                'name' => 'plugin_semaphore_overview',
                'description' => 'Read-only view of Ansible Semaphore projects, available remediation templates, and recent task execution statuses via the Semaphore plugin.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Optional specific Semaphore project ID to inspect templates and recent tasks'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_semaphore_task_output',
                'description' => 'Fetch full Ansible task metadata and stdout/logs from Semaphore for a specific task_id to diagnose failed or completed playbooks.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'task_id' => ['type' => 'integer', 'description' => 'Semaphore task ID'],
                        'project_id' => ['type' => 'integer', 'description' => 'Optional Semaphore project ID'],
                    ],
                    'required' => ['task_id'],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_semaphore_schedules_and_events',
                'description' => 'List active Semaphore Ansible schedules and recent project audit events.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'project_id' => ['type' => 'integer', 'description' => 'Optional Semaphore project ID'],
                        'limit' => ['type' => 'integer', 'description' => 'Max recent events (default 25)'],
                    ],
                ],
            ];
        }

        if ($bridges[self::BRIDGE_MTR]['enabled']) {
            $tools[] = [
                'name' => 'plugin_mtr_device_history',
                'description' => 'Read recent MTR path snapshots and full hop-by-hop details (internal vs ISP hops, loss %, avg RTT, jitter) for a LibreNMS device from the installed librenms-mtr plugin.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max recent snapshots to list (default 10, max 30)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_fleet_overview',
                'description' => 'Get fleet-wide MTR path health overview from librenms-mtr: total snapshots, available probe vantages, and latest trace status/loss/RTT per device (optionally filtered to degraded/lossy paths).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Optional status filter (e.g. degraded, critical, ok)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices to return (default 30, max 100)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_run_trace',
                'description' => 'Execute a live LibreNMS-enriched MTR trace to an authorized device using librenms-mtr (automatically selects the configured vantage/poller group and enriches every hop with LibreNMS device names & internal/ISP tags).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname (if device_id is not known)'],
                        'target' => ['type' => 'string', 'description' => 'Optional override IP/hostname target'],
                        'protocol' => ['type' => 'string', 'description' => 'Optional protocol (icmp, tcp, udp)'],
                        'count' => ['type' => 'integer', 'description' => 'Optional probe count (default from MTR settings)'],
                    ],
                ],
            ];
        }

        if ($bridges[self::BRIDGE_WEBSSH]['enabled']) {
            $tools[] = [
                'name' => 'plugin_webssh_audit_sessions',
                'description' => 'Inspect recent WebSSH terminal audit sessions (who connected, target device, duration) from librenms-webssh, or fetch the recorded transcript of a specific session_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional LibreNMS device_id filter'],
                        'hostname' => ['type' => 'string', 'description' => 'Optional device hostname filter'],
                        'session_id' => ['type' => 'string', 'description' => 'Optional session_id to read the recorded session transcript'],
                        'limit' => ['type' => 'integer', 'description' => 'Max recent sessions (default 20, max 50)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_webssh_snippets_and_jumps',
                'description' => 'List OS-specific CLI command snippets and configured SSH jump hosts from librenms-webssh.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'os' => ['type' => 'string', 'description' => 'Optional device OS (e.g. aos8, ios, routeros, junos, edgeos) to fetch OS-tailored command snippets'],
                    ],
                ],
            ];
        }

        // Append tools from any dynamically auto-discovered plugin bridges
        foreach ($bridges as $bMeta) {
            if (empty($bMeta['enabled']) || empty($bMeta['dynamic_class'])) {
                continue;
            }
            try {
                $dynCls = (string) $bMeta['dynamic_class'];
                /** @var object $inst */
                $inst = new $dynCls($this->user);
                foreach ((array) $inst->listTools() as $dt) {
                    if (is_array($dt) && ! empty($dt['name'])) {
                        $tools[] = $dt;
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return $tools;
    }

    public static function handlesTool(string $toolName): bool
    {
        return str_starts_with($toolName, 'plugin_');
    }

    /**
     * Executes a read-only plugin bridge tool and returns a normalized MCP-like result.
     *
     * @param array<string, mixed> $arguments
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function callTool(string $name, array $arguments = [], int $maxChars = 14000): array
    {
        try {
            $data = match ($name) {
                'plugin_list_installed' => $this->discover(),
                'plugin_graylog_device_logs' => $this->callGraylogDeviceLogs($arguments),
                'plugin_graylog_fleet_overview' => $this->callGraylogFleetOverview($arguments),
                'plugin_nautobot_device' => $this->callNautobotDevice($arguments),
                'plugin_nautobot_port' => $this->callNautobotPort($arguments),
                'plugin_nautobot_trace_cable' => $this->callNautobotTraceCable($arguments),
                'plugin_nautobot_lldp_cable_audit' => $this->callNautobotLldpCableAudit($arguments),
                'plugin_nautobot_fleet_overview' => $this->callNautobotFleetOverview(),
                'plugin_akvorado_top_talkers' => $this->callAkvoradoTopTalkers($arguments),
                'plugin_akvorado_device_traffic' => $this->callAkvoradoDeviceTraffic($arguments),
                'plugin_akvorado_exporter_inventory' => $this->callAkvoradoExporterInventory(),
                'plugin_semaphore_overview' => $this->callSemaphoreOverview($arguments),
                'plugin_semaphore_task_output' => $this->callSemaphoreTaskOutput($arguments),
                'plugin_semaphore_schedules_and_events' => $this->callSemaphoreSchedulesAndEvents($arguments),
                'plugin_mtr_device_history' => $this->callMtrDeviceHistory($arguments),
                'plugin_mtr_fleet_overview' => $this->callMtrFleetOverview($arguments),
                'plugin_mtr_run_trace' => $this->callMtrRunTrace($arguments),
                'plugin_webssh_audit_sessions' => $this->callWebSshAuditSessions($arguments),
                'plugin_webssh_snippets_and_jumps' => $this->callWebSshSnippetsAndJumps($arguments),
                default => $this->callDynamicBridgeTool($name, $arguments),
            };

            $encoded = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            $text = is_string($encoded) ? $encoded : '(empty plugin response)';
            $truncated = false;
            if ($maxChars > 0 && strlen($text) > $maxChars) {
                $text = substr($text, 0, $maxChars)."\n\n[Plugin output truncated at {$maxChars} characters]";
                $truncated = true;
            }

            return [
                'text' => $text,
                'images' => [],
                'isError' => isset($data['error']) && empty($data['ok']),
                'truncated' => $truncated,
            ];
        } catch (Throwable $e) {
            return [
                'text' => 'Plugin bridge error ('.$name.'): '.$e->getMessage(),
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
    private function callGraylogDeviceLogs(array $args): array
    {
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Device not found or you do not have access to it in LibreNMS.'];
        }

        $service = app()->make('LibreNMS\\Plugins\\Graylog\\Services\\GraylogDataService');
        $query = [
            'q' => (string) ($args['q'] ?? ''),
            'range' => max(300, min(604800, (int) ($args['range_seconds'] ?? 3600))),
            'limit' => max(10, min(100, (int) ($args['limit'] ?? 30))),
        ];
        if (isset($args['max_level']) && is_numeric($args['max_level'])) {
            $query['level'] = max(0, min(7, (int) $args['max_level']));
        }

        $req = Request::create('/plugin/ai/bridge/graylog', 'GET', $query);
        $res = $service->searchForDevice($device, $req);

        // Keep response concise for LLM context
        $rows = [];
        foreach (array_slice((array) ($res['rows'] ?? []), 0, 40) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $rows[] = [
                'timestamp' => $row['timestamp'] ?? ($row['fields']['timestamp'] ?? ''),
                'level' => $row['level'] ?? ($row['severity'] ?? ''),
                'source' => $row['source'] ?? '',
                'message' => substr((string) ($row['message'] ?? ''), 0, 500),
            ];
        }

        return [
            'ok' => (bool) ($res['ok'] ?? true),
            'device' => ['device_id' => $device->device_id, 'hostname' => $device->hostname],
            'total' => $res['total'] ?? count($rows),
            'query' => $res['query'] ?? '',
            'error' => $res['error'] ?? null,
            'rows' => $rows,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callGraylogFleetOverview(array $args): array
    {
        $service = app()->make('LibreNMS\\Plugins\\Graylog\\Services\\GraylogDataService');
        $range = max(300, min(604800, (int) ($args['range_seconds'] ?? 3600)));

        return $service->fleetOverview($this->user, $range, false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callNautobotDevice(array $args): array
    {
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Device not found or you do not have access to it in LibreNMS.'];
        }

        $service = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');

        return $service->forDevice($device, false);
    }

    /**
     * @return array<string, mixed>
     */
    private function callNautobotFleetOverview(): array
    {
        $service = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');

        return $service->fleetOverview(false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callAkvoradoTopTalkers(array $args): array
    {
        if ($this->user === null) {
            return ['error' => 'Authenticated LibreNMS user required for Akvorado flow queries.'];
        }

        $service = app()->make('LibreNMS\\Plugins\\AkvoradoFlow\\Services\\GlobalTrafficService');
        $minutes = max(5, min(1440, (int) ($args['minutes'] ?? 30)));
        $metric = in_array((string) ($args['metric'] ?? 'l3bps'), ['l3bps', 'pps'], true)
            ? (string) ($args['metric'] ?? 'l3bps')
            : 'l3bps';
        $dimension = trim((string) ($args['dimension'] ?? 'SrcAddr')) ?: 'SrcAddr';

        return $service->summary($this->user, $minutes, $metric, $dimension, []);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callAkvoradoDeviceTraffic(array $args): array
    {
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Device not found or you do not have access to it in LibreNMS.'];
        }

        $port = null;
        if (! empty($args['port_id']) && class_exists(Port::class)) {
            $port = Port::query()
                ->where('device_id', $device->device_id)
                ->where('port_id', (int) $args['port_id'])
                ->first();
        }

        $service = app()->make('LibreNMS\\Plugins\\AkvoradoFlow\\Services\\TrafficService');
        $minutes = max(5, min(1440, (int) ($args['minutes'] ?? 30)));
        $dimension = trim((string) ($args['dimension'] ?? 'SrcAddr')) ?: 'SrcAddr';
        $includeLag = ! empty($args['include_lag_members']);
        $comparePrev = ! empty($args['compare_previous']);

        return $service->panel($device, $port, $minutes, 'l3bps', $dimension, [], null, null, $includeLag, $comparePrev);
    }

    /** @return array<string, mixed> */
    private function callAkvoradoExporterInventory(): array
    {
        $inv = app()->make('LibreNMS\\Plugins\\AkvoradoFlow\\Services\\ExporterInventory');
        $known = $inv->known();
        $observed = $inv->observedAddresses();

        return [
            'ok' => true,
            'known_count' => count($known),
            'observed_count' => count($observed),
            'known_exporters' => array_slice($known, 0, 50),
            'observed_addresses' => array_slice($observed, 0, 50),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callNautobotPort(array $args): array
    {
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Device not found or you do not have access to it in LibreNMS.'];
        }
        $port = null;
        if (class_exists(Port::class)) {
            $pq = Port::query()->where('device_id', $device->device_id);
            if (! empty($args['port_id'])) {
                $port = $pq->where('port_id', (int) $args['port_id'])->first();
            } elseif (! empty($args['ifname'])) {
                $ifn = trim((string) $args['ifname']);
                $port = $pq->where(static function ($w) use ($ifn): void {
                    $w->where('ifName', $ifn)->orWhere('ifDescr', $ifn);
                })->first();
            }
        }
        if ($port === null) {
            return ['error' => 'Port not found on device. Provide port_id or ifname.'];
        }
        $service = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');

        return $service->forPort($device, $port, false);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callNautobotTraceCable(array $args): array
    {
        $ifaceId = trim((string) ($args['interface_id'] ?? ''));
        if ($ifaceId === '') {
            return ['error' => 'interface_id (Nautobot UUID) is required.'];
        }
        $service = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');

        return $service->traceInterface($ifaceId);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callNautobotLldpCableAudit(array $args): array
    {
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Device not found or you do not have access to it in LibreNMS.'];
        }
        $service = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');
        $devData = $service->forDevice($device, false);
        $nbCables = (array) ($devData['cables'] ?? ($devData['device']['cables'] ?? []));

        return [
            'ok' => true,
            'device' => ['device_id' => $device->device_id, 'hostname' => $device->hostname],
            'lldp_cable_audit' => $service->buildLldpCableAudit($device, $nbCables),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callSemaphoreTaskOutput(array $args): array
    {
        $taskId = (int) ($args['task_id'] ?? 0);
        if ($taskId <= 0) {
            return ['error' => 'task_id is required.'];
        }
        $projectId = isset($args['project_id']) && is_numeric($args['project_id']) ? (int) $args['project_id'] : null;
        $svc = app()->make('LibreNMS\\Plugins\\Semaphore\\Services\\TaskService');

        return $svc->taskWithOutput($taskId, $projectId);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callSemaphoreSchedulesAndEvents(array $args): array
    {
        $projectId = isset($args['project_id']) && is_numeric($args['project_id']) ? (int) $args['project_id'] : null;
        $limit = max(5, min(50, (int) ($args['limit'] ?? 25)));
        $svc = app()->make('LibreNMS\\Plugins\\Semaphore\\Services\\TaskService');
        $templates = $svc->templates($projectId);

        return [
            'ok' => true,
            'schedules' => $svc->schedules($templates, $projectId),
            'events' => $svc->events($limit, $projectId),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callWebSshAuditSessions(array $args): array
    {
        $cls = 'LibreNMS\\Plugins\\WebSsh\\Services\\AuditLogReader';
        if (! class_exists($cls)) {
            return ['error' => 'WebSSH plugin is not installed.'];
        }
        /** @var object $reader */
        $reader = new $cls();
        $sessionId = trim((string) ($args['session_id'] ?? ''));
        if ($sessionId !== '') {
            $meta = $reader->findSession($sessionId);
            if ($meta === null) {
                return ['error' => 'WebSSH session not found.'];
            }
            $transcript = $reader->readTranscript($sessionId);

            return [
                'ok' => true,
                'session' => $meta,
                'transcript' => $transcript !== null ? substr($transcript, 0, 10000) : null,
            ];
        }

        $deviceId = null;
        if (! empty($args['device_id']) || ! empty($args['hostname'])) {
            $dev = $this->resolveAuthorizedDevice($args);
            if ($dev === null) {
                return ['error' => 'Authorized device not found.'];
            }
            $deviceId = (int) $dev->device_id;
        }
        $limit = max(5, min(50, (int) ($args['limit'] ?? 20)));

        return [
            'ok' => true,
            'sessions' => $reader->recent($deviceId, $limit, $this->user),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callWebSshSnippetsAndJumps(array $args): array
    {
        $snipCls = 'LibreNMS\\Plugins\\WebSsh\\Services\\CommandSnippets';
        $jumpCls = 'LibreNMS\\Plugins\\WebSsh\\Services\\JumpHostStore';
        $os = trim((string) ($args['os'] ?? '')) ?: null;

        $snippets = class_exists($snipCls) ? $snipCls::forOs($os) : [];
        $jumps = [];
        if (class_exists($jumpCls)) {
            /** @var object $js */
            $js = new $jumpCls();
            $jumps = $js->allForUser($this->user);
        }

        return [
            'ok' => true,
            'os' => $os,
            'snippets' => $snippets,
            'jump_hosts' => $jumps,
        ];
    }

    /**
     * Routes a tool call to any dynamically auto-discovered plugin bridge.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function callDynamicBridgeTool(string $toolName, array $arguments): array
    {
        $disc = $this->discover();
        foreach ($disc['bridges'] as $bMeta) {
            if (empty($bMeta['enabled']) || empty($bMeta['dynamic_class'])) {
                continue;
            }
            if (! in_array($toolName, (array) ($bMeta['tools'] ?? []), true)) {
                continue;
            }
            $dynCls = (string) $bMeta['dynamic_class'];
            /** @var object $inst */
            $inst = new $dynCls($this->user);

            return (array) $inst->callTool($toolName, $arguments);
        }

        return ['error' => "Unknown plugin bridge tool: {$toolName}"];
    }

    private function findDynamicBridgeClass(string $pluginName): ?string
    {
        $studly = str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $pluginName)));
        foreach ([
            "LibreNMS\\Plugins\\{$studly}\\Services\\AiToolBridge",
            "LibreNMS\\Plugins\\{$studly}\\AiToolBridge",
        ] as $candidate) {
            if (class_exists($candidate) && method_exists($candidate, 'listTools') && method_exists($candidate, 'callTool')) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callSemaphoreOverview(array $args): array
    {
        $client = app()->make('LibreNMS\\Plugins\\Semaphore\\Services\\SemaphoreClient');
        $projects = $client->get('/api/projects');
        if (! is_array($projects)) {
            return ['error' => 'Could not fetch Semaphore projects.'];
        }

        $targetProjectId = isset($args['project_id']) && is_numeric($args['project_id'])
            ? (int) $args['project_id']
            : null;

        $summary = [];
        foreach (array_slice($projects, 0, 5) as $proj) {
            if (! is_array($proj) || empty($proj['id'])) {
                continue;
            }
            $pid = (int) $proj['id'];
            if ($targetProjectId !== null && $pid !== $targetProjectId) {
                continue;
            }

            $templates = [];
            $recentTasks = [];
            try {
                $rawTemplates = $client->get('/api/project/'.$pid.'/templates');
                foreach (array_slice((array) $rawTemplates, 0, 20) as $tpl) {
                    if (is_array($tpl)) {
                        $templates[] = [
                            'id' => $tpl['id'] ?? null,
                            'name' => $tpl['name'] ?? '',
                            'playbook' => $tpl['playbook'] ?? '',
                            'type' => $tpl['type'] ?? '',
                        ];
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }

            try {
                $rawTasks = $client->get('/api/project/'.$pid.'/tasks/last');
                foreach (array_slice((array) $rawTasks, 0, 10) as $task) {
                    if (is_array($task)) {
                        $recentTasks[] = [
                            'id' => $task['id'] ?? null,
                            'template_id' => $task['template_id'] ?? null,
                            'status' => $task['status'] ?? '',
                            'message' => $task['message'] ?? '',
                            'created' => $task['created'] ?? '',
                            'start' => $task['start'] ?? '',
                            'end' => $task['end'] ?? '',
                        ];
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }

            $summary[] = [
                'project_id' => $pid,
                'name' => (string) ($proj['name'] ?? ''),
                'templates' => $templates,
                'recent_tasks' => $recentTasks,
            ];
        }

        return [
            'ok' => true,
            'projects_count' => count($projects),
            'projects' => $summary,
        ];
    }

    /**
     * Resolves a LibreNMS device strictly scoped to the logged-in user's permissions.
     *
     * @param array<string, mixed> $args
     */
    private function resolveAuthorizedDevice(array $args): ?Device
    {
        if (! class_exists(Device::class)) {
            return null;
        }

        $query = Device::query();
        if ($this->user !== null && method_exists(Device::class, 'scopeHasAccess')) {
            $query->hasAccess($this->user);
        }

        if (! empty($args['device_id']) && is_numeric($args['device_id'])) {
            return $query->where('device_id', (int) $args['device_id'])->first();
        }

        $hostname = trim((string) ($args['hostname'] ?? ''));
        if ($hostname !== '') {
            $exact = (clone $query)->where('hostname', $hostname)->orWhere('sysName', $hostname)->first();
            if ($exact !== null) {
                return $exact;
            }

            return $query->where('hostname', 'like', '%'.$hostname.'%')->first();
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callMtrDeviceHistory(array $args): array
    {
        $cls = 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService';
        if (! class_exists($cls)) {
            return ['error' => 'MTR plugin is not installed.'];
        }
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Authorized LibreNMS device not found. Provide a valid device_id or hostname.'];
        }
        $limit = max(1, min(30, (int) ($args['limit'] ?? 10)));
        /** @var object $svc */
        $svc = new $cls();
        $store = $svc->snapshotStore();
        $snapshots = $store->listForDevice((int) $device->device_id, $limit);
        $latestDetail = null;
        if ($snapshots !== [] && ! empty($snapshots[0]['id'])) {
            $latestDetail = $store->find((int) $snapshots[0]['id']);
        }

        return [
            'ok' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'default_vantage' => $svc->resolveDefaultVantageForDevice($device),
            'snapshot_count' => count($snapshots),
            'recent_snapshots' => $snapshots,
            'latest_snapshot_detail' => $latestDetail,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callMtrFleetOverview(array $args): array
    {
        $cls = 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService';
        if (! class_exists($cls)) {
            return ['error' => 'MTR plugin is not installed.'];
        }
        $limit = max(5, min(100, (int) ($args['limit'] ?? 30)));
        $status = trim((string) ($args['status'] ?? '')) ?: null;
        /** @var object $svc */
        $svc = new $cls();
        $store = $svc->snapshotStore();

        return [
            'ok' => true,
            'stats' => $store->stats(),
            'vantages' => $svc->availableVantages(),
            'latest_per_device' => $store->listLatestPerDevice($limit, $status),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callMtrRunTrace(array $args): array
    {
        $cls = 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService';
        if (! class_exists($cls)) {
            return ['error' => 'MTR plugin is not installed.'];
        }
        $device = $this->resolveAuthorizedDevice($args);
        if ($device === null) {
            return ['error' => 'Authorized LibreNMS device not found. Provide a valid device_id or hostname.'];
        }
        $options = [];
        if (! empty($args['protocol'])) {
            $options['protocol'] = strtolower(trim((string) $args['protocol']));
        }
        if (! empty($args['count'])) {
            $options['count'] = max(1, min(20, (int) $args['count']));
        }
        $target = trim((string) ($args['target'] ?? '')) ?: null;
        $username = (string) ($this->user?->username ?? 'librenms-ai');
        /** @var object $svc */
        $svc = new $cls();
        $res = $svc->runForDevice($device, $target, $options, $username, 'ai', null, true);

        return [
            'ok' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'result' => $res,
        ];
    }

    private function getActivePluginNames(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }

        try {
            return Plugin::query()
                ->where('plugin_active', 1)
                ->orderBy('plugin_name')
                ->pluck('plugin_name')
                ->map(static fn ($n): string => (string) $n)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param array<int, string> $activePlugins
     */
    private function isPluginAvailable(string $pluginName, string $serviceClass, array $activePlugins): bool
    {
        if (! class_exists($serviceClass)) {
            return false;
        }
        if ($activePlugins !== [] && ! in_array($pluginName, $activePlugins, true)) {
            return false;
        }
        $enabledMap = SettingsStore::get('enabled_bridges', []);
        if (is_array($enabledMap) && array_key_exists($pluginName, $enabledMap) && ! $enabledMap[$pluginName]) {
            return false;
        }

        return true;
    }
}
