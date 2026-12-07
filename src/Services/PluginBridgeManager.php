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
                'description' => 'Inspect Source-of-Truth device details, racks, sites, cables, circuits & drift',
                'tools' => ['plugin_nautobot_device', 'plugin_nautobot_fleet_overview'],
            ],
            self::BRIDGE_AKVORADO => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_AKVORADO, 'LibreNMS\\Plugins\\AkvoradoFlow\\Services\\GlobalTrafficService', $activePlugins),
                'label' => 'Akvorado Flow',
                'description' => 'Query NetFlow/sFlow top talkers and per-device traffic breakdowns',
                'tools' => ['plugin_akvorado_top_talkers', 'plugin_akvorado_device_traffic'],
            ],
            self::BRIDGE_SEMAPHORE => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_SEMAPHORE, 'LibreNMS\\Plugins\\Semaphore\\Services\\SemaphoreClient', $activePlugins),
                'label' => 'Semaphore',
                'description' => 'Read Ansible projects, available templates & recent task execution statuses',
                'tools' => ['plugin_semaphore_overview'],
            ],
            self::BRIDGE_MTR => [
                'enabled' => $this->isPluginAvailable(self::BRIDGE_MTR, 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService', $activePlugins),
                'label' => 'MTR Path & Latency',
                'description' => 'Query enriched MTR hop-by-hop snapshots, fleet path health & run live MTR traces via configured vantages',
                'tools' => ['plugin_mtr_device_history', 'plugin_mtr_fleet_overview', 'plugin_mtr_run_trace'],
            ],
        ];

        return [
            'active_plugins' => $activePlugins,
            'bridges' => $bridges,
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
                'description' => 'List all installed and enabled LibreNMS plugins and which live plugin data bridges (Graylog, Nautobot, Akvorado, Semaphore, MTR) are active.',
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
                    ],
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
                'plugin_nautobot_fleet_overview' => $this->callNautobotFleetOverview(),
                'plugin_akvorado_top_talkers' => $this->callAkvoradoTopTalkers($arguments),
                'plugin_akvorado_device_traffic' => $this->callAkvoradoDeviceTraffic($arguments),
                'plugin_semaphore_overview' => $this->callSemaphoreOverview($arguments),
                'plugin_mtr_device_history' => $this->callMtrDeviceHistory($arguments),
                'plugin_mtr_fleet_overview' => $this->callMtrFleetOverview($arguments),
                'plugin_mtr_run_trace' => $this->callMtrRunTrace($arguments),
                default => ['error' => "Unknown plugin bridge tool: {$name}"],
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

        return $service->panel($device, $port, $minutes, 'l3bps', $dimension);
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
