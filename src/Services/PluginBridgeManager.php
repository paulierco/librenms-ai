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
    public const BRIDGE_OPS_HUB = 'ops-hub';

    /**
     * Formalized Specialized-Plugin-First Provider Arbitration Matrix (v2.26.0 — Section 6.1 #3).
     *
     * Eliminates overlapping/duplicate diagnostic runs when specialized LibreNMS plugins are
     * installed and compatible, while preserving native AI fallbacks with explicit provenance,
     * confidence, and limitations.
     *
     * @var array<string, array{preferred_plugins: array<int, string>, native_fallback: string, plugin_confidence: string, native_confidence: string, native_limitations: string}>
     */
    public const WORKFLOW_PROVIDER_MATRIX = [
        'site_health' => [
            'preferred_plugins' => [self::BRIDGE_OPS_HUB],
            'native_fallback' => 'SiteHealthScoreService',
            'plugin_confidence' => 'high (canonical Ops Hub operational scorer)',
            'native_confidence' => 'medium (harmonized native AI scorer)',
            'native_limitations' => 'Does not include Ops Hub cached snapshot history or maintenance overrides unless supplied.',
        ],
        'lan_path_analysis' => [
            'preferred_plugins' => [self::BRIDGE_OPS_HUB, self::BRIDGE_NAUTOBOT],
            'native_fallback' => 'LanPathTracer',
            'plugin_confidence' => 'high (specialized topology + Source-of-Truth cable verification)',
            'native_confidence' => 'medium (LLDP/CDP + FDB + STP native path calculation)',
            'native_limitations' => 'Physical patch-panel cabling is unverified without Nautobot.',
        ],
        'config_compliance' => [
            'preferred_plugins' => [self::BRIDGE_NAUTOBOT, self::BRIDGE_SEMAPHORE],
            'native_fallback' => 'oxidized_fleet_drift',
            'plugin_confidence' => 'high (Golden Config / Ansible compliance source of truth)',
            'native_confidence' => 'medium (Oxidized text diff vs golden baseline)',
            'native_limitations' => 'Line-based config diff without Nautobot intended-config rendering.',
        ],
        'optical_analysis' => [
            'preferred_plugins' => [self::BRIDGE_OPS_HUB],
            'native_fallback' => 'OpticalAnalysisService',
            'plugin_confidence' => 'high (Ops Hub fleet optical telemetry)',
            'native_confidence' => 'high (native RRD OLS degradation slope & DDM analysis)',
            'native_limitations' => 'Scoped to LibreNMS polled DDM sensors.',
        ],
        'traffic_investigation' => [
            'preferred_plugins' => [self::BRIDGE_AKVORADO],
            'native_fallback' => 'device_ports',
            'plugin_confidence' => 'high (NetFlow/sFlow flow-level top talkers & ASNs)',
            'native_confidence' => 'low (interface octet counters only; no flow/src-dst breakdown)',
            'native_limitations' => 'Cannot identify top talker IPs/applications without Akvorado Flow.',
        ],
        'network_diagnostics' => [
            'preferred_plugins' => [self::BRIDGE_MTR],
            'native_fallback' => 'NetworkDiagService',
            'plugin_confidence' => 'high (MTR multi-vantage hop-by-hop SLA & route-flip history)',
            'native_confidence' => 'medium (single-vantage ping/traceroute/DNS)',
            'native_limitations' => 'No historical route-flip timeline or SLA tracking without MTR plugin.',
        ],
        'change_validation' => [
            'preferred_plugins' => [self::BRIDGE_SEMAPHORE],
            'native_fallback' => 'ChangeValidationService',
            'plugin_confidence' => 'high (Semaphore playbook execution & task correlation)',
            'native_confidence' => 'medium (native 8-domain pre/post LibreNMS state snapshot diff)',
            'native_limitations' => 'No Ansible task stdout/schedule correlation without Semaphore plugin.',
        ],
    ];

    /**
     * Deterministically selects the authoritative evidence provider for a diagnostic workflow:
     *   1. Prefers the specialized plugin when installed, enabled, and compatible.
     *   2. Falls back to native AI diagnostics when unavailable.
     *   3. Explicitly identifies the selected provider, confidence, limitations, and sets
     *      `skip_native_duplicate = true` when a specialized plugin owns the workflow.
     *
     * @param array<int, string> $enabledBridges Active bridge slugs (e.g. ['ops-hub', 'nautobot', 'akvorado-flow'])
     * @return array{
     *   workflow: string,
     *   selected_provider: string,
     *   provider_type: string,
     *   fallback_used: bool,
     *   fallback_reason: ?string,
     *   confidence: string,
     *   limitations: array<int, string>,
     *   skip_native_duplicate: bool
     * }
     */
    public static function selectEvidenceProvider(string $workflow, array $enabledBridges): array
    {
        $wf = strtolower(trim($workflow));
        $enabledSet = array_fill_keys(array_map('strtolower', $enabledBridges), true);
        $spec = self::WORKFLOW_PROVIDER_MATRIX[$wf] ?? null;

        if ($spec === null) {
            return [
                'workflow' => $wf,
                'selected_provider' => 'native_ai',
                'provider_type' => 'native_ai',
                'fallback_used' => false,
                'fallback_reason' => null,
                'confidence' => 'medium',
                'limitations' => [],
                'skip_native_duplicate' => false,
            ];
        }

        foreach ($spec['preferred_plugins'] as $pluginSlug) {
            if (isset($enabledSet[$pluginSlug])) {
                return [
                    'workflow' => $wf,
                    'selected_provider' => 'plugin:'.$pluginSlug,
                    'provider_type' => 'specialized_plugin',
                    'fallback_used' => false,
                    'fallback_reason' => null,
                    'confidence' => $spec['plugin_confidence'],
                    'limitations' => [],
                    'skip_native_duplicate' => true,
                ];
            }
        }

        return [
            'workflow' => $wf,
            'selected_provider' => 'native_ai:'.$spec['native_fallback'],
            'provider_type' => 'native_ai',
            'fallback_used' => true,
            'fallback_reason' => 'Specialized plugin(s) ['.implode(', ', $spec['preferred_plugins']).'] not installed or disabled; using native AI fallback.',
            'confidence' => $spec['native_confidence'],
            'limitations' => [$spec['native_limitations']],
            'skip_native_duplicate' => false,
        ];
    }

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
                'description' => 'Query MTR hop-by-hop snapshots, Route-Flip Path Change timelines, SLA reports (with Maint exclusion), Poller Mesh & live DSCP/multi-vantage traces (devices & external targets)',
                'tools' => ['plugin_mtr_device_history', 'plugin_mtr_fleet_overview', 'plugin_mtr_run_trace', 'plugin_mtr_sla_report', 'plugin_mtr_mesh_matrix'],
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

        foreach ($bridges as $bKey => &$bInfo) {
            $bInfo['contract'] = PluginBridgeContract::describeBridge(
                (string) $bKey,
                ! empty($bInfo['enabled']),
                (array) ($bInfo['tools'] ?? [])
            );
        }
        unset($bInfo);

        return [
            'contract_version' => PluginBridgeContract::CONTRACT_VERSION,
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
                'description' => 'Read recent MTR path snapshots, full hop-by-hop details (internal vs ISP hops, loss %, avg RTT), and Path Change History (Route-Flip Timeline) for either a LibreNMS device (device_id/hostname) OR an external/SaaS target (target, e.g. 1.1.1.1 or outlook.office365.com).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'LibreNMS device hostname'],
                        'target' => ['type' => 'string', 'description' => 'External/SaaS target IP or hostname (use instead of device_id/hostname for non-LibreNMS targets)'],
                        'vantage' => ['type' => 'string', 'description' => 'Optional vantage ID filter'],
                        'limit' => ['type' => 'integer', 'description' => 'Max recent snapshots to list (default 10, max 30)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_fleet_overview',
                'description' => 'Get fleet-wide MTR path health overview from librenms-mtr: snapshot stats, storage backend status (SQLite WAL vs JSON), available probe vantages, and latest trace status/loss/RTT per device.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'description' => 'Optional status filter (e.g. degraded, critical, ok)'],
                        'vantage' => ['type' => 'string', 'description' => 'Optional vantage ID filter'],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices to return (default 30, max 100)'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_run_trace',
                'description' => 'Execute a live LibreNMS-enriched MTR trace to an authorized device OR an external/SaaS target (ad-hoc) via librenms-mtr. Supports DSCP/QoS class probing (BE, EF, AF41, AF21, CS1), packet_size (64-1500B for MTU checks), IPv4/IPv6, specific vantage, or parallel multi-vantage (all_vantages=true).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id (omit for external ad-hoc target)'],
                        'hostname' => ['type' => 'string', 'description' => 'LibreNMS device hostname'],
                        'target' => ['type' => 'string', 'description' => 'Target IP/hostname (required for external/SaaS targets, optional override for devices)'],
                        'protocol' => ['type' => 'string', 'description' => 'Optional protocol: icmp, tcp, udp'],
                        'count' => ['type' => 'integer', 'description' => 'Optional probe cycles (1-20)'],
                        'packet_size' => ['type' => 'integer', 'description' => 'Optional packet size in bytes (64-1500, e.g. 1400 or 1472 for PMTUD)'],
                        'dscp' => ['type' => 'string', 'description' => 'Optional DSCP/QoS class: BE (CS0), EF (Voice/46), AF41 (Video/34), AF21 (Critical/18), CS1 (Bulk/8)'],
                        'ip_version' => ['type' => 'string', 'description' => 'Optional IP version: auto, 4, 6'],
                        'vantage' => ['type' => 'string', 'description' => 'Optional specific vantage ID (e.g. local or remote probe ID)'],
                        'all_vantages' => ['type' => 'boolean', 'description' => 'Set true to run parallel multi-vantage MTR from all enabled probe locations'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_sla_report',
                'description' => 'Query the librenms-mtr SLA Report (Healthy %, P95 RTT, Avg Loss, Worst Status, and Maintenance Window exclusions) across LibreNMS devices or External/SaaS targets.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'description' => 'Lookback window in days (default 7, e.g. 1, 7, 30, 90)'],
                        'vantage' => ['type' => 'string', 'description' => 'Optional vantage/location ID filter'],
                        'search' => ['type' => 'string', 'description' => 'Optional hostname or target IP search filter'],
                        'only_external' => ['type' => 'boolean', 'description' => 'Set true to show only External/SaaS targets'],
                    ],
                ],
            ];
            $tools[] = [
                'name' => 'plugin_mtr_mesh_matrix',
                'description' => 'Inspect the site-to-site MTR Poller Mesh Matrix (latency & packet loss between all configured MTR probe vantages).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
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

        return array_map(
            static fn (array $t): array => PluginBridgeContract::decorateToolSchema(
                $t,
                PluginBridgeContract::bridgeKeyForTool((string) ($t['name'] ?? ''))
            ),
            $tools
        );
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
        $startedAt = microtime(true);
        $bridgeKey = PluginBridgeContract::bridgeKeyForTool($name);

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
                'plugin_mtr_sla_report' => $this->callMtrSlaReport($arguments),
                'plugin_mtr_mesh_matrix' => $this->callMtrMeshMatrix(),
                'plugin_webssh_audit_sessions' => $this->callWebSshAuditSessions($arguments),
                'plugin_webssh_snippets_and_jumps' => $this->callWebSshSnippetsAndJumps($arguments),
                default => $this->callDynamicBridgeTool($name, $arguments),
            };

            return PluginBridgeContract::wrapResponse($bridgeKey, $name, is_array($data) ? $data : ['data' => $data], $startedAt, $maxChars);
        } catch (Throwable $e) {
            return PluginBridgeContract::wrapResponse($bridgeKey, $name, [
                'ok' => false,
                'error' => 'Plugin bridge error ('.$name.'): '.$e->getMessage(),
            ], $startedAt, $maxChars);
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
        $limit = max(1, min(30, (int) ($args['limit'] ?? 10)));
        $vantage = trim((string) ($args['vantage'] ?? '')) ?: null;
        /** @var object $svc */
        $svc = new $cls();
        $store = $svc->snapshotStore();

        $extTarget = trim((string) ($args['target'] ?? ''));
        $device = (! empty($args['device_id']) || ! empty($args['hostname'])) ? $this->resolveAuthorizedDevice($args) : null;

        if ($device === null && $extTarget !== '') {
            $snapshots = method_exists($store, 'listForTarget') ? $store->listForTarget($extTarget, $limit) : [];
            $latestDetail = ($snapshots !== [] && ! empty($snapshots[0]['id'])) ? $store->find((int) $snapshots[0]['id']) : null;
            $analytics = method_exists($store, 'targetAnalytics') ? $store->targetAnalytics($extTarget, $vantage, 15) : null;

            return [
                'ok' => true,
                'target' => $extTarget,
                'snapshot_count' => count($snapshots),
                'recent_snapshots' => $snapshots,
                'latest_snapshot_detail' => $latestDetail,
                'path_changes_and_analytics' => $analytics,
            ];
        }

        if ($device === null) {
            return ['error' => 'Authorized LibreNMS device or external target not found. Provide device_id, hostname, or target.'];
        }

        $snapshots = $store->listForDevice((int) $device->device_id, $limit);
        $latestDetail = ($snapshots !== [] && ! empty($snapshots[0]['id'])) ? $store->find((int) $snapshots[0]['id']) : null;
        $analytics = method_exists($store, 'deviceAnalytics') ? $store->deviceAnalytics((int) $device->device_id, $vantage, 15) : null;

        return [
            'ok' => true,
            'device_id' => (int) $device->device_id,
            'hostname' => (string) $device->hostname,
            'default_vantage' => $svc->resolveDefaultVantageForDevice($device),
            'snapshot_count' => count($snapshots),
            'recent_snapshots' => $snapshots,
            'latest_snapshot_detail' => $latestDetail,
            'path_changes_and_analytics' => $analytics,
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
        $vantage = trim((string) ($args['vantage'] ?? '')) ?: null;
        /** @var object $svc */
        $svc = new $cls();
        $store = $svc->snapshotStore();

        return [
            'ok' => true,
            'stats' => $store->stats(),
            'storage_info' => method_exists($store, 'storageInfo') ? $store->storageInfo() : null,
            'vantages' => $svc->availableVantages(),
            'latest_per_device' => $store->listLatestPerDevice($limit, $status, $vantage),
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
        $options = [];
        if (! empty($args['protocol'])) {
            $options['protocol'] = strtolower(trim((string) $args['protocol']));
        }
        if (! empty($args['count'])) {
            $options['count'] = max(1, min(20, (int) $args['count']));
        }
        if (! empty($args['packet_size']) && is_numeric($args['packet_size'])) {
            $options['packet_size'] = max(64, min(1500, (int) $args['packet_size']));
        }
        if (! empty($args['ip_version'])) {
            $options['ip_version'] = strtolower(trim((string) $args['ip_version']));
        }
        if (! empty($args['vantage'])) {
            $options['vantage'] = trim((string) $args['vantage']);
        }
        if (isset($args['dscp']) && trim((string) $args['dscp']) !== '') {
            $dscpKey = strtoupper(trim((string) $args['dscp']));
            $dscpToTos = [
                'BE' => 0, 'CS0' => 0,
                'CS1' => 32, '8' => 32,
                'AF21' => 72, '18' => 72,
                'AF41' => 136, '34' => 136,
                'EF' => 184, '46' => 184,
            ];
            $options['tos'] = $dscpToTos[$dscpKey] ?? (is_numeric($dscpKey) ? max(0, min(255, (int) $dscpKey)) : 0);
        }

        $target = trim((string) ($args['target'] ?? '')) ?: null;
        $allVantages = ! empty($args['all_vantages']);
        $username = (string) ($this->user?->username ?? 'librenms-ai');
        /** @var object $svc */
        $svc = new $cls();

        $device = (! empty($args['device_id']) || ! empty($args['hostname'])) ? $this->resolveAuthorizedDevice($args) : null;
        if ($device !== null) {
            if ($allVantages && method_exists($svc, 'runMultiForDevice') && method_exists($svc, 'allEnabledVantageIds')) {
                $vIds = $svc->allEnabledVantageIds();
                $res = $svc->runMultiForDevice($device, $target, $vIds, $options, $username, 'ai', null, true);
            } else {
                $res = $svc->runForDevice($device, $target, $options, $username, 'ai', null, true);
            }

            return [
                'ok' => true,
                'device_id' => (int) $device->device_id,
                'hostname' => (string) $device->hostname,
                'multi_vantage' => $allVantages,
                'result' => $res,
            ];
        }

        if ($target === null) {
            return ['error' => 'Provide either an authorized device_id/hostname or an external target IP/hostname.'];
        }

        if ($allVantages && method_exists($svc, 'runMultiAdHoc') && method_exists($svc, 'allEnabledVantageIds')) {
            $vIds = $svc->allEnabledVantageIds();
            $res = $svc->runMultiAdHoc($target, $vIds, $options, $username, true, null, 'ai');
        } else {
            $res = $svc->runAdHoc($target, $options, $username, true, null, 'ai');
        }

        return [
            'ok' => true,
            'target' => $target,
            'multi_vantage' => $allVantages,
            'result' => $res,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function callMtrSlaReport(array $args): array
    {
        $cls = 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService';
        if (! class_exists($cls)) {
            return ['error' => 'MTR plugin is not installed.'];
        }
        $days = max(1, min(365, (int) ($args['days'] ?? 7)));
        $vantage = trim((string) ($args['vantage'] ?? '')) ?: null;
        $search = trim((string) ($args['search'] ?? '')) ?: null;
        $onlyExt = ! empty($args['only_external']);
        /** @var object $svc */
        $svc = new $cls();
        $store = $svc->snapshotStore();
        if (! method_exists($store, 'buildSlaReport')) {
            return ['error' => 'Installed librenms-mtr version does not support buildSlaReport (upgrade to v1.7+).'];
        }

        return [
            'ok' => true,
            'sla_report' => $store->buildSlaReport($days, $vantage, null, $search, $onlyExt),
        ];
    }

    /** @return array<string, mixed> */
    private function callMtrMeshMatrix(): array
    {
        $cls = 'LibreNMS\\Plugins\\Mtr\\Services\\MtrDataService';
        if (! class_exists($cls)) {
            return ['error' => 'MTR plugin is not installed.'];
        }
        /** @var object $svc */
        $svc = new $cls();
        if (! method_exists($svc, 'meshNodes') || ! method_exists($svc, 'buildMeshMatrix')) {
            return ['error' => 'Installed librenms-mtr version does not support Poller Mesh Matrix.'];
        }
        $nodes = $svc->meshNodes();

        return [
            'ok' => true,
            'nodes' => $nodes,
            'matrix' => $svc->buildMeshMatrix($nodes),
        ];
    }

    /**
     * #17 Integration Dependency & Evidence Impact Assessment:
     * Given a list of degraded or unavailable sibling integrations (e.g. ['nautobot', 'graylog']),
     * returns the exact operational consequences, degraded vs. trustworthy evidence dimensions,
     * evidence coverage percentage, and a concise prompt/UI notice so engineers know what parts
     * of an AI investigation remain trustworthy.
     *
     * @param array<int, string> $degradedBridges
     * @return array{
     *   evidence_coverage: 'full'|'reduced',
     *   coverage_pct: int,
     *   degraded_bridges: array<int, array{bridge:string, dimension:string, consequences:array<int, string>}>,
     *   trustworthy_dimensions: array<int, string>,
     *   degraded_dimensions: array<int, string>,
     *   summary: string
     * }
     */
    public static function assessIntegrationImpact(array $degradedBridges): array
    {
        $catalog = [
            self::BRIDGE_NAUTOBOT => [
                'dimension' => 'Physical Inventory, Cabling & Lifecycle',
                'consequences' => [
                    'Physical documentation stale',
                    'Cable traces unavailable',
                    'Lifecycle information unavailable',
                ],
            ],
            self::BRIDGE_GRAYLOG => [
                'dimension' => 'Centralized Syslog & Event Correlation',
                'consequences' => [
                    'Syslog correlation unavailable',
                    'Historical flap and NAC logs missing',
                ],
            ],
            self::BRIDGE_AKVORADO => [
                'dimension' => 'NetFlow / sFlow Traffic & Capacity',
                'consequences' => [
                    'Top-talker and flow breakdown unavailable',
                    'Congestion attribution limited to SNMP counters',
                ],
            ],
            self::BRIDGE_MTR => [
                'dimension' => 'Active Path & Latency Probing',
                'consequences' => [
                    'Live hop-by-hop loss and latency unavailable',
                    'Asymmetric path verification degraded',
                ],
            ],
            self::BRIDGE_SEMAPHORE => [
                'dimension' => 'Change & Automation History',
                'consequences' => [
                    'Recent deployment correlation unavailable',
                    'Automated pre/post-change checks unavailable',
                ],
            ],
            self::BRIDGE_WEBSSH => [
                'dimension' => 'Live CLI Verification',
                'consequences' => [
                    'Direct browser SSH console unavailable',
                    'Live show-command verification degraded',
                ],
            ],
            'ops-hub' => [
                'dimension' => 'Cross-Site Health & Incident Correlation',
                'consequences' => [
                    'Shared Ops Hub site health snapshots unavailable',
                    'AI falls back to native LibreNMS DB calculations',
                ],
            ],
        ];

        $normalized = [];
        foreach ($degradedBridges as $b) {
            $k = strtolower(trim((string) $b));
            if ($k !== '') {
                $normalized[$k] = true;
            }
        }

        // Native LibreNMS SNMP/DB telemetry is always trustworthy unless core DB itself fails
        $trustworthy = ['Native LibreNMS SNMP, Ports, Alerts & Poller Telemetry'];
        $degradedDims = [];
        $degradedDetails = [];

        foreach ($catalog as $key => $meta) {
            if (isset($normalized[$key])) {
                $degradedDims[] = $meta['dimension'];
                $degradedDetails[] = [
                    'bridge' => $key,
                    'dimension' => $meta['dimension'],
                    'consequences' => $meta['consequences'],
                ];
            } else {
                $trustworthy[] = $meta['dimension'];
            }
        }

        // Also capture any unknown/custom degraded bridge names
        foreach (array_keys($normalized) as $k) {
            if (! isset($catalog[$k])) {
                $dim = ucwords(str_replace(['-', '_'], ' ', $k)).' Telemetry';
                $degradedDims[] = $dim;
                $degradedDetails[] = [
                    'bridge' => $k,
                    'dimension' => $dim,
                    'consequences' => [$dim.' unavailable'],
                ];
            }
        }

        $totalDims = count($trustworthy) + count($degradedDims);
        $coveragePct = $totalDims > 0 ? (int) round((count($trustworthy) / $totalDims) * 100) : 100;
        $isReduced = $degradedDetails !== [];

        $summary = $isReduced
            ? sprintf(
                'Reduced evidence coverage (%d%%): %s unavailable. Native LibreNMS SNMP/DB telemetry remains trustworthy.',
                $coveragePct,
                implode(', ', array_map(static fn (array $d): string => $d['bridge'], $degradedDetails))
            )
            : 'Full evidence coverage (100%): all active integrations and native LibreNMS telemetry are operational.';

        return [
            'evidence_coverage' => $isReduced ? 'reduced' : 'full',
            'coverage_pct' => $coveragePct,
            'degraded_bridges' => $degradedDetails,
            'trustworthy_dimensions' => $trustworthy,
            'degraded_dimensions' => $degradedDims,
            'summary' => $summary,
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
