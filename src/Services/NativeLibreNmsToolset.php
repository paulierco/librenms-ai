<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\ApiClients\Oxidized;
use App\Facades\LibrenmsConfig;
use App\Models\Device;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LibreNMS\Util\Graph;
use RuntimeException;
use Throwable;

/**
 * Native Direct LibreNMS Toolset (read-only, RBAC-scoped, zero HTTP hops).
 * Queries LibreNMS's own MySQL database and Oxidized HTTP API directly in PHP
 * using the same canonical tool names as librenms-mcp so all prompts, runbooks,
 * and saved query patterns work identically with 10-50x lower latency.
 */
final class NativeLibreNmsToolset
{
    private const SAFE_DEVICE_COLS = [
        'device_id', 'hostname', 'sysName', 'display', 'ip', 'os', 'version',
        'hardware', 'features', 'serial', 'status', 'status_reason', 'uptime',
        'last_polled', 'last_polled_timetaken', 'last_discovered',
        'last_discovered_timetaken', 'location_id', 'disabled', 'ignore',
        'type', 'bgpLocalAs', 'purpose',
    ];

    /** @var array<int, int>|null Cached authorized device IDs for non-admin users */
    private ?array $allowedDeviceIds = null;
    private bool $allowedLoaded = false;

    public function __construct(
        private readonly mixed $user = null,
    ) {
    }

    /**
     * Checks whether a tool name is natively supported by this direct toolset.
     */
    public static function handlesTool(string $toolName): bool
    {
        return in_array($toolName, self::toolNames(), true);
    }

    /**
     * @return array<int, string>
     */
    public static function toolNames(): array
    {
        return [
            'devices_list',
            'device_get',
            'device_ports',
            'port_get',
            'ports_search',
            'alerts_get',
            'alert_get_by_id',
            'alert_rules_list',
            'logs_eventlog',
            'logs_syslog',
            'logs_alertlog',
            'sensors_list',
            'bgp_list',
            'ospf_list',
            'links_list',
            'fdb_search',
            'arp_search',
            'vlans_list',
            'nac_list',
            'device_outages',
            'device_availability',
            'oxidized_list',
            'oxidized_config_get',
            'oxidized_config_search',
            'oxidized_versions',
            'oxidized_diff',
            'device_graph',
            'port_graph',
            'sensor_graph',
            'fleet_capacity_scan',
            'alert_noise_audit',
            'log_pattern_cluster',
            'blast_radius',
            'fleet_security_scan',
            'correlate_active_alerts',
            'alert_rule_coverage_gap',
            'change_impact_correlation',
            'oxidized_fleet_drift',
            'client_locate',
            'lan_path_trace',
            'endpoint_diagnose',
            'port_deep_diagnose',
            'aos_vc_diagnose',
            'vlan_consistency_audit',
            'storm_loop_investigate',
            'optical_predictive_analysis',
            'change_snapshot_capture',
            'change_snapshot_compare',
            'change_snapshot_list',
            'incident_sync_and_list',
            'incident_get',
            'incident_link_ticket',
            'incident_shift_handover',
            'incident_find_similar',
            'site_health_audit',
            'stp_topology_audit',
            'lacp_consistency_audit',
            'mac_flapping_audit',
            'poe_fleet_audit',
        ];
    }

    /**
     * Tool definitions in standard MCP/LLM schema format.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getTools(): array
    {
        return [
            [
                'name' => 'devices_list',
                'description' => 'List LibreNMS devices (native direct DB). Filter by hostname/query, os, status (0=down, 1=up), type, or location.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Substring match on hostname, sysName, display, IP, hardware, or OS.'],
                        'os' => ['type' => 'string', 'description' => 'Exact or partial OS filter (e.g. aos7, aos8, routeros, ios).'],
                        'status' => ['type' => 'integer', 'description' => '0 for down devices, 1 for up devices.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices to return (default 50, max 200).'],
                        'offset' => ['type' => 'integer', 'description' => 'Pagination offset for large fleets (default 0).'],
                    ],
                ],
            ],
            [
                'name' => 'device_get',
                'description' => 'Get full safe metadata, uptime, polling duration, OS, hardware, and location for a single LibreNMS device by device_id or hostname.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname or IP if device_id is not known.'],
                    ],
                ],
            ],
            [
                'name' => 'device_ports',
                'description' => 'List interfaces/ports for a LibreNMS device with admin/oper status, speed, errors, discards, and description.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'only_issues' => ['type' => 'boolean', 'description' => 'If true, return only down, errored, or discarding ports.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max ports to return (default 100, max 300).'],
                    ],
                    'required' => ['device_id'],
                ],
            ],
            [
                'name' => 'port_get',
                'description' => 'Get detailed counters, errors, discards, speed, and description for a single port_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'port_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS port_id.'],
                    ],
                    'required' => ['port_id'],
                ],
            ],
            [
                'name' => 'ports_search',
                'description' => 'Search ports across LibreNMS devices by description, ifName, ifAlias, or circuit.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Search term matching ifAlias, ifDescr, ifName, or circuit.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max ports (default 40).'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'alerts_get',
                'description' => 'List LibreNMS alerts (defaults to active alerts: state=1). Filter optionally by device_id or state (1=active, 2=acknowledged).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'state' => ['type' => 'integer', 'description' => 'Alert state (1=active, 2=acked, 0=recovered). Default 1.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max alerts (default 50).'],
                    ],
                ],
            ],
            [
                'name' => 'alert_get_by_id',
                'description' => 'Get full details of a specific LibreNMS alert by alert ID.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'alert_id' => ['type' => 'integer', 'description' => 'Numeric alert ID.'],
                    ],
                    'required' => ['alert_id'],
                ],
            ],
            [
                'name' => 'alert_rules_list',
                'description' => 'List configured LibreNMS alert rules with severity, disabled status, and query/builder.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Optional name filter.'],
                        'only_enabled' => ['type' => 'boolean', 'description' => 'If true, only return enabled rules.'],
                    ],
                ],
            ],
            [
                'name' => 'logs_eventlog',
                'description' => 'Fetch recent LibreNMS eventlog entries (device state changes, port flaps, sensor thresholds, poller warnings).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'hours' => ['type' => 'integer', 'description' => 'Lookback window in hours (default 24).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max entries (default 60).'],
                    ],
                ],
            ],
            [
                'name' => 'logs_syslog',
                'description' => 'Fetch recent LibreNMS syslog messages for a device or across the fleet.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'query' => ['type' => 'string', 'description' => 'Optional substring filter on syslog message.'],
                        'hours' => ['type' => 'integer', 'description' => 'Lookback window in hours (default 24).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max entries (default 60).'],
                    ],
                ],
            ],
            [
                'name' => 'logs_alertlog',
                'description' => 'Fetch recent LibreNMS alert history (alert_log) for a device or fleet.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max entries (default 40).'],
                    ],
                ],
            ],
            [
                'name' => 'sensors_list',
                'description' => 'List hardware/health sensors (temperature, fans, PSU, voltage, optical dBm, PoE) for a device or filtered by class.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'sensor_class' => ['type' => 'string', 'description' => 'Optional class (temperature, dbm, power, fanspeed, voltage, state, current).'],
                        'only_abnormal' => ['type' => 'boolean', 'description' => 'If true, only return sensors outside warn/high/low thresholds.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max sensors (default 100).'],
                    ],
                ],
            ],
            [
                'name' => 'bgp_list',
                'description' => 'List BGP peers with remote AS, state, admin status, updates, and last error.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'only_down' => ['type' => 'boolean', 'description' => 'If true, only return peers not in established state.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max peers (default 80).'],
                    ],
                ],
            ],
            [
                'name' => 'ospf_list',
                'description' => 'List OSPF neighbors with router ID, IP, state, and event count.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max neighbors (default 80).'],
                    ],
                ],
            ],
            [
                'name' => 'links_list',
                'description' => 'List LLDP/CDP neighbor links for a device (great for topology maps and blast-radius analysis).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric device_id.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max links (default 100).'],
                    ],
                    'required' => ['device_id'],
                ],
            ],
            [
                'name' => 'fdb_search',
                'description' => 'Search switch MAC/FDB table (ports_fdb) by MAC address or device_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'mac' => ['type' => 'string', 'description' => 'MAC address (any format: aa:bb:cc:dd:ee:ff or aabbccddeeff).'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max entries (default 50).'],
                    ],
                ],
            ],
            [
                'name' => 'arp_search',
                'description' => 'Search ARP table (ipv4_mac) by IPv4 address, MAC address, or device_id.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'ip' => ['type' => 'string', 'description' => 'IPv4 address or substring.'],
                        'mac' => ['type' => 'string', 'description' => 'MAC address (any format).'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max entries (default 50).'],
                    ],
                ],
            ],
            [
                'name' => 'vlans_list',
                'description' => 'List VLANs configured on a device or across devices.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'vlan' => ['type' => 'integer', 'description' => 'Optional numeric VLAN ID filter.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows (default 100).'],
                    ],
                ],
            ],
            [
                'name' => 'nac_list',
                'description' => 'List 802.1X / MAB / UNP Network Access Control (NAC) clients from LibreNMS ports_nac table (username, MAC, IP, port, VLAN, auth method, authc/authz status, domain, historical flag).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'mac' => ['type' => 'string', 'description' => 'Optional MAC address filter.'],
                        'username' => ['type' => 'string', 'description' => 'Optional username filter.'],
                        'include_historical' => ['type' => 'boolean', 'description' => 'If true, include historical/disconnected NAC sessions (default false = active only).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max NAC entries (default 100).'],
                    ],
                ],
            ],
            [
                'name' => 'device_outages',
                'description' => 'List recorded outages (going_down / up_again) for a LibreNMS device.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric device_id.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max outages (default 30).'],
                    ],
                    'required' => ['device_id'],
                ],
            ],
            [
                'name' => 'device_availability',
                'description' => 'Get 24h, 7d, 30d, and 1y availability percentages for a LibreNMS device.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric device_id.'],
                    ],
                    'required' => ['device_id'],
                ],
            ],
            [
                'name' => 'oxidized_list',
                'description' => 'List Oxidized backup nodes and their last backup status/time directly from LibreNMS Oxidized integration.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Optional hostname substring filter.'],
                        'only_failed' => ['type' => 'boolean', 'description' => 'If true, only return nodes whose last backup was not success.'],
                    ],
                ],
            ],
            [
                'name' => 'oxidized_config_get',
                'description' => 'Fetch the latest running configuration for a device directly from Oxidized.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric device_id (preferred).'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname if device_id is not provided.'],
                    ],
                ],
            ],
            [
                'name' => 'oxidized_config_search',
                'description' => 'Search across Oxidized device configurations for a keyword/command/IP.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Text to search across Oxidized configs.'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'device_graph',
                'description' => 'Render a live LibreNMS RRD graph PNG for a device (displayed inline in chat & PDF exports). Common graph_type values: device_bits, device_processor, device_mempool, device_ping_perf, device_poller_perf, device_temperature, device_uptime, device_storage, device_availability.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'graph_type' => ['type' => 'string', 'description' => 'Graph type (default: device_bits). Examples: device_bits, device_processor, device_mempool, device_ping_perf, device_poller_perf, device_temperature.'],
                        'from' => ['type' => 'string', 'description' => 'Time window start (default: -24h). Examples: -6h, -24h, -7d, -30d, -1y.'],
                        'width' => ['type' => 'integer', 'description' => 'Image width in pixels (default 720, max 1200).'],
                        'height' => ['type' => 'integer', 'description' => 'Image height in pixels (default 260, max 600).'],
                    ],
                    'required' => ['device_id'],
                ],
            ],
            [
                'name' => 'port_graph',
                'description' => 'Render a live LibreNMS RRD graph PNG for a specific interface/port_id (displayed inline in chat & PDF exports). Common graph_type values: port_bits, port_errors, port_upkts, port_nupkts, port_percent.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'port_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS port_id.'],
                        'graph_type' => ['type' => 'string', 'description' => 'Graph type (default: port_bits). Examples: port_bits, port_errors, port_upkts, port_percent.'],
                        'from' => ['type' => 'string', 'description' => 'Time window start (default: -24h). Examples: -6h, -24h, -7d, -30d.'],
                        'width' => ['type' => 'integer', 'description' => 'Image width in pixels (default 720, max 1200).'],
                        'height' => ['type' => 'integer', 'description' => 'Image height in pixels (default 260, max 600).'],
                    ],
                    'required' => ['port_id'],
                ],
            ],
            [
                'name' => 'sensor_graph',
                'description' => 'Render a live LibreNMS RRD graph PNG for a hardware/optical sensor_id (temperature, optical dBm, power, fan, voltage) displayed inline in chat & PDF exports.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'sensor_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS sensor_id.'],
                        'from' => ['type' => 'string', 'description' => 'Time window start (default: -24h). Examples: -6h, -24h, -7d, -30d.'],
                        'width' => ['type' => 'integer', 'description' => 'Image width in pixels (default 520, max 1200).'],
                        'height' => ['type' => 'integer', 'description' => 'Image height in pixels (default 170, max 600).'],
                    ],
                    'required' => ['sensor_id'],
                ],
            ],
            [
                'name' => 'fleet_capacity_scan',
                'description' => 'Proactive preventive-maintenance scan across LibreNMS: finds optical transceivers (dBm) approaching or below low thresholds (failing SFPs), high-utilization up interfaces (>65% of ifSpeed), ports with active error deltas, and storage/memory pools above 80%.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id to scope the scan to a single device.'],
                        'util_threshold_pct' => ['type' => 'integer', 'description' => 'Port utilization % threshold (default 65).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max items per category (default 20).'],
                    ],
                ],
            ],
            [
                'name' => 'oxidized_versions',
                'description' => 'List recent Oxidized configuration backup versions (git commit OIDs & timestamps) for a device — great for change correlation.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname if device_id is not provided.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max versions to return (default 10).'],
                    ],
                ],
            ],
            [
                'name' => 'oxidized_diff',
                'description' => 'Fetch a line-by-line Oxidized configuration diff for a device between two versions (defaults to comparing the latest config against the previous backup).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname if device_id is not provided.'],
                        'oid' => ['type' => 'string', 'description' => 'Optional newer git OID (defaults to latest version).'],
                        'oid2' => ['type' => 'string', 'description' => 'Optional older git OID (defaults to previous version).'],
                    ],
                ],
            ],
            [
                'name' => 'alert_noise_audit',
                'description' => 'Datadog Watchdog / Davis style alert fatigue & blind-spot audit over the last N days: ranks noisiest alert rules, noisiest devices, and detects alerting blind spots (errored ports or down BGP peers with no active alerts).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'days' => ['type' => 'integer', 'description' => 'Lookback window in days (default 30, max 90).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max rows per ranking (default 15).'],
                    ],
                ],
            ],
            [
                'name' => 'log_pattern_cluster',
                'description' => 'Datadog Log Patterns style clustering: compresses hundreds/thousands of LibreNMS syslog & eventlog lines into Top N normalized templates (masking IPs, MACs, ports, numbers) with counts and sample messages.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional device_id filter.'],
                        'hours' => ['type' => 'integer', 'description' => 'Lookback hours (default 24, max 168).'],
                        'source' => ['type' => 'string', 'description' => 'Log source: "both" (default), "syslog", or "eventlog".'],
                        'limit' => ['type' => 'integer', 'description' => 'Top templates to return (default 15).'],
                    ],
                ],
            ],
            [
                'name' => 'blast_radius',
                'description' => 'Dynatrace Smartscape style multi-hop LLDP/CDP dependency & blast-radius analyzer: walks 1-3 hops from a device to count impacted neighbor devices, active ports, NAC clients, and BGP/OSPF peers, plus returns clean edges for a Mermaid diagram.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Numeric LibreNMS device_id.'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname if device_id is not provided.'],
                        'hops' => ['type' => 'integer', 'description' => 'Max LLDP/CDP hops to walk (1-3, default 2).'],
                    ],
                ],
            ],
            [
                'name' => 'fleet_security_scan',
                'description' => 'Bits AI Security Analyst native posture scan: audits LibreNMS devices for legacy SNMPv1/v2c vs SNMPv3, firmware/OS version distribution (for CVE matching), NAC auth status breakdown, and recent authentication/DoS syslog bursts.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'os' => ['type' => 'string', 'description' => 'Optional OS filter (e.g. aos7, aos8, routeros, ios).'],
                        'limit' => ['type' => 'integer', 'description' => 'Max sample devices per finding (default 25).'],
                    ],
                ],
            ],
            [
                'name' => 'correlate_active_alerts',
                'description' => 'Datadog Event Management style alert storm correlator: groups active LibreNMS alerts by shared location, LLDP/CDP upstream topology links, and 5-minute time windows to pinpoint the probable root-cause device vs downstream symptom alerts.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'window_minutes' => ['type' => 'integer', 'description' => 'Time clustering window in minutes (default 10, max 120).'],
                    ],
                ],
            ],
            [
                'name' => 'alert_rule_coverage_gap',
                'description' => 'Monitor Recommendations & coverage gap auditor: inspects enabled LibreNMS alert rules and identifies blind spots (BGP peers, optical DDM sensors, high-error ports, storage/memory) plus returns ready-to-import LibreNMS Alert Rule SQL/JSON recommendations.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Max sample devices per blind spot (default 15).'],
                    ],
                ],
            ],
            [
                'name' => 'change_impact_correlation',
                'description' => 'Change Tracking / Regression detector: correlates recent device reboots, OS/firmware changes, and config events in LibreNMS eventlog/alert_log against subsequent alert spikes, BGP flaps, or interface errors over the last 24h-168h.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hours' => ['type' => 'integer', 'description' => 'Lookback window in hours (default 48, max 168).'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id filter.'],
                    ],
                ],
            ],
            [
                'name' => 'oxidized_fleet_drift',
                'description' => 'Fleet Config-Drift & Golden Baseline Auditor: fetches Oxidized running configs for multiple devices matching an OS or hostname filter and checks baseline compliance (remote syslog, NTP, SNMPv3 vs v1/v2c, SSH vs Telnet/HTTP, AAA/RADIUS, plus optional custom required/forbidden regex patterns) to highlight config drift across the fleet.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'os' => ['type' => 'string', 'description' => 'Optional LibreNMS OS filter (e.g. aos8, aos7, edgeos, routeros, ios).'],
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional hostname substring filter (e.g. switch, core, berlin).'],
                        'required_pattern' => ['type' => 'string', 'description' => 'Optional regex/substring that EVERY matched device config should contain.'],
                        'forbidden_pattern' => ['type' => 'string', 'description' => 'Optional regex/substring that NO matched device config should contain.'],
                        'limit' => ['type' => 'integer', 'description' => 'Max devices to fetch from Oxidized (default 10, max 20).'],
                    ],
                ],
            ],
            [
                'name' => 'client_locate',
                'description' => '1-Query Endpoint Locator ("Where is this endpoint?"): accepts an IPv4 address, MAC address (any format), or 802.1X username and correlates ARP (ipv4_mac), FDB (ports_fdb), NAC (ports_nac), ports, VLANs, and LLDP/CDP links in one query — automatically separating probable edge access switchports from LLDP/CDP uplink trunk ports.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'IPv4 address, MAC address (aa:bb:cc:dd:ee:ff or aabb.ccdd.eeff), or 802.1X username'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'lan_path_trace',
                'description' => 'Deterministic LAN Forwarding-Path Tracer & L2/L3 Verifier: computes the exact hop-by-hop path between two endpoints (IP, MAC, 802.1X username, or device hostname) using LibreNMS ARP, FDB, LLDP/CDP links, VLANs, LACP/LAG, STP, interface errors/discards, SFP dBm optics, MAC movement, L3 routing table, and optional Nautobot cables. Returns verified hops, anomalies, and a ready-to-render Mermaid diagram.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'source' => ['type' => 'string', 'description' => 'Source endpoint: IPv4 address, MAC address, 802.1X username, or LibreNMS device hostname/ID'],
                        'destination' => ['type' => 'string', 'description' => 'Destination endpoint: IPv4 address, MAC address, 802.1X username, or LibreNMS device hostname/ID'],
                        'vlan' => ['type' => 'integer', 'description' => 'Optional explicit VLAN ID to verify across every hop'],
                    ],
                    'required' => ['source', 'destination'],
                ],
            ],
            [
                'name' => 'endpoint_diagnose',
                'description' => '7-Point Deterministic Endpoint Connectivity Troubleshooter: takes an IP, MAC, or 802.1X username and checks switch/port, physical link/speed/duplex, FDB MAC learning & flapping, 802.1X/MAB NAC status, assigned VLAN, IP/ARP presence, and interface error deltas — returning a deterministic probable root cause.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Endpoint IPv4 address, MAC address, or 802.1X username'],
                    ],
                    'required' => ['query'],
                ],
            ],
            [
                'name' => 'port_deep_diagnose',
                'description' => '10-Category Advanced Port Diagnostics (delta-focused): inspects speed/duplex/state, current bps & utilization %, error & discard deltas (vs cumulative), optical DDM & PoE sensors, active NAC sessions, VLANs/STP/LLDP/FDB, LACP/LAG members, and 7-day port flap/event history.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'port_id' => ['type' => 'integer', 'description' => 'LibreNMS port_id'],
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id (use with ifname if port_id unknown)'],
                        'ifname' => ['type' => 'string', 'description' => 'Interface name (e.g. 1/1/17)'],
                    ],
                ],
            ],
            [
                'name' => 'aos_vc_diagnose',
                'description' => 'Alcatel-Lucent OmniSwitch AOS6/AOS8 Virtual Chassis Diagnostics: detects VC member failures, VFL link/error issues, inconsistent member firmware revisions, PSU/fan/optic threshold failures, recent takeover/split-brain/certified-vs-working events, and UNP/NAC failures even when the logical switch is UP.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'LibreNMS device_id'],
                        'hostname' => ['type' => 'string', 'description' => 'Device hostname'],
                    ],
                ],
            ],
            [
                'name' => 'vlan_consistency_audit',
                'description' => 'Deterministic VLAN Consistency & OT-Leak Auditor: compares ports_vlans across neighboring LLDP/CDP switch trunks to detect missing VLANs, native/tagged-vs-untagged mismatches, and optional OT VLANs leaking outside expected hostname segments.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname substring filter'],
                        'ot_vlans' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional list of OT VLAN IDs to audit for segment leakage'],
                        'allowed_ot_hostname_pattern' => ['type' => 'string', 'description' => 'Optional hostname substring/regex where OT VLANs are permitted'],
                    ],
                ],
            ],
            [
                'name' => 'storm_loop_investigate',
                'description' => 'Broadcast Storm & Network Loop Probable Initiating-Port Investigator: correlates broadcast/multicast PPS, ingress congestion, error/discard bursts, STP transitions/blocking, high CPU, and loopback/MAC-flap syslogs to rank the probable initiating port(s).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hours' => ['type' => 'integer', 'description' => 'Lookback window in hours (default 6, max 48)'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id filter'],
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname substring filter'],
                    ],
                ],
            ],
            [
                'name' => 'optical_predictive_analysis',
                'description' => 'Predictive Optical Transceiver Analysis: deterministically detects gradually deteriorating fibers (OLS RRD trend slope & days-to-threshold forecast), intermittent optical fluctuations, bidirectional fiber-link TX/RX attenuation asymmetry across LLDP/CDP neighbors, transceiver temperature-related degradation, and increasing CRC error deltas correlated with optical power degradation.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname substring filter'],
                        'days' => ['type' => 'integer', 'description' => 'RRD historical trend lookback in days (default 30, range 3-90)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max suspect transceivers to return (default 25, max 60)'],
                    ],
                ],
            ],
            [
                'name' => 'change_snapshot_capture',
                'description' => 'Pre-Change / Post-Change Snapshot Capture (Semaphore-integrated): captures and persists a deterministic 8-domain baseline (Port status, VLANs & LACP, OSPF/BGP neighbors, NAC sessions, Device availability/alerts, CPU/Memory, LLDP topology, Oxidized config hash) before or after a Semaphore/Ansible network change.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'device_id' => ['type' => 'integer', 'description' => 'Single target device_id'],
                        'device_ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Multiple target device_ids (up to 50)'],
                        'hostname_contains' => ['type' => 'string', 'description' => 'Site or hostname substring filter'],
                        'phase' => ['type' => 'string', 'enum' => ['pre', 'post'], 'description' => 'Snapshot phase (default: pre)'],
                        'change_label' => ['type' => 'string', 'description' => 'Human-readable change ticket or description'],
                        'semaphore_project_id' => ['type' => 'integer', 'description' => 'Optional Semaphore project ID'],
                        'semaphore_task_id' => ['type' => 'integer', 'description' => 'Optional Semaphore task ID to correlate'],
                        'semaphore_template' => ['type' => 'string', 'description' => 'Optional Semaphore template/playbook name'],
                    ],
                ],
            ],
            [
                'name' => 'change_snapshot_compare',
                'description' => 'Post-Change Validation & Regression Detector (Semaphore-integrated): compares a saved pre-change snapshot against a post-change snapshot (auto-capturing live post-change state if post_snapshot_id is omitted) across all 8 domains and correlates the linked Semaphore task status/output to return a PASS / WARNING / FAIL verdict.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['pre_snapshot_id'],
                    'properties' => [
                        'pre_snapshot_id' => ['type' => 'string', 'description' => 'Snapshot ID returned by change_snapshot_capture'],
                        'post_snapshot_id' => ['type' => 'string', 'description' => 'Optional saved post-change snapshot ID (if omitted, automatically captures live post-change state)'],
                        'semaphore_project_id' => ['type' => 'integer', 'description' => 'Optional Semaphore project ID override'],
                        'semaphore_task_id' => ['type' => 'integer', 'description' => 'Optional Semaphore task ID to correlate with the change'],
                    ],
                ],
            ],
            [
                'name' => 'change_snapshot_list',
                'description' => 'List saved pre-change and post-change validation snapshots accessible to the current user (with linked Semaphore task IDs and device counts).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'limit' => ['type' => 'integer', 'description' => 'Max snapshots to return (default 20, max 50)'],
                    ],
                ],
            ],
            [
                'name' => 'incident_sync_and_list',
                'description' => 'Persistent AI Incident Engine: correlates & deduplicates active LibreNMS alerts into consolidated INC-AI-XXXX incidents (using LLDP/CDP topology & location), checks active maintenance windows, identifies recurring incidents, detects recoveries (auto-generating Post-Incident Reports), and lists open/resolved incidents.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'status' => ['type' => 'string', 'enum' => ['open', 'resolved', 'all'], 'description' => 'Filter incidents by status (default: open)'],
                        'limit' => ['type' => 'integer', 'description' => 'Max incidents to return (default 20, max 50)'],
                    ],
                ],
            ],
            [
                'name' => 'incident_get',
                'description' => 'Retrieve full details for a persistent incident (INC-AI-XXXX) including affected devices, probable root cause, supporting evidence, timeline, ServiceNow ticket association, and Post-Incident Report (PIR).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['incident_id'],
                    'properties' => [
                        'incident_id' => ['type' => 'string', 'description' => 'Persistent incident ID, e.g. INC-AI-0042'],
                    ],
                ],
            ],
            [
                'name' => 'incident_link_ticket',
                'description' => 'Associate a ServiceNow (or Jira/GLPI) ticket number/URL with a persistent INC-AI-XXXX incident, or set auto_create=true to create one via the configured Ticketing integration.',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['incident_id'],
                    'properties' => [
                        'incident_id' => ['type' => 'string', 'description' => 'Persistent incident ID, e.g. INC-AI-0042'],
                        'ticket_number' => ['type' => 'string', 'description' => 'Existing ServiceNow/Jira ticket number (e.g. INC0012345)'],
                        'ticket_url' => ['type' => 'string', 'description' => 'Optional direct URL to the ticket'],
                        'provider' => ['type' => 'string', 'description' => 'Ticketing system (default: servicenow)'],
                        'auto_create' => ['type' => 'boolean', 'description' => 'If true and ticket_number is empty, create the ticket via configured TicketingService'],
                    ],
                ],
            ],
            [
                'name' => 'incident_shift_handover',
                'description' => 'Generate a NOC Shift Handover Report summarizing all open INC-AI incidents, recently resolved incidents (with MTTR and PIR links), recurring incident hotspots, and critical incidents missing a ServiceNow ticket.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hours' => ['type' => 'integer', 'description' => 'Lookback window in hours for resolved incidents (default 12, max 168)'],
                    ],
                ],
            ],
            [
                'name' => 'incident_find_similar',
                'description' => 'Search previously resolved INC-AI incidents matching a device, site, or symptom to surface proven root causes, MTTR, and Post-Incident Report fixes (/find-similar).',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['query'],
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Symptom, hostname, location, or alert keyword'],
                        'limit' => ['type' => 'integer', 'description' => 'Max similar incidents to return (default 10)'],
                    ],
                ],
            ],
            [
                'name' => 'site_health_audit',
                'description' => 'Complete Site LAN Health Report (/site-health): deterministically scores site availability, active alerts, interface error deltas, low-margin optics, and high-CPU switches.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname_contains' => ['type' => 'string', 'description' => 'Site/hostname prefix or substring filter'],
                        'location' => ['type' => 'string', 'description' => 'LibreNMS location substring filter'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                    ],
                ],
            ],
            [
                'name' => 'stp_topology_audit',
                'description' => 'STP Topology & Unexpected Root Bridge Auditor (/stp-audit): detects multiple or access-tier STP root bridges, high topology-change counts, and blocking/discarding ports.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname filter'],
                        'location' => ['type' => 'string', 'description' => 'Optional location filter'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                    ],
                ],
            ],
            [
                'name' => 'lacp_consistency_audit',
                'description' => 'LACP / Link Aggregation Consistency Auditor (/lacp-audit): detects down LAG member ports, speed mismatches across bundle members, and asymmetric error deltas.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname filter'],
                        'location' => ['type' => 'string', 'description' => 'Optional location filter'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                    ],
                ],
            ],
            [
                'name' => 'mac_flapping_audit',
                'description' => 'MAC Address Movement & Flapping Auditor (/mac-flapping): detects MAC addresses learned on multiple ports per switch and correlates recent MAC-move/flap syslogs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname filter'],
                        'hours' => ['type' => 'integer', 'description' => 'Syslog lookback window in hours (default 6, max 48)'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                    ],
                ],
            ],
            [
                'name' => 'poe_fleet_audit',
                'description' => 'PoE Consumption, Budget & Failure Auditor (/poe-audit): identifies switches nearing PoE power budget limits (>= 75%) and recent PoE fault/overload/denied syslogs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'hostname_contains' => ['type' => 'string', 'description' => 'Optional site/hostname filter'],
                        'location' => ['type' => 'string', 'description' => 'Optional location filter'],
                        'device_id' => ['type' => 'integer', 'description' => 'Optional single device_id scope'],
                    ],
                ],
            ],
        ];
    }

    /**
     * Executes a native direct tool and returns an MCP-compatible result array.
     * Throws RuntimeException if the tool cannot be fulfilled natively (allowing
     * AiAgentService to fall back to librenms-mcp when in native_first mode).
     *
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, mixed>, isError: bool, truncated: bool}
     */
    public function callTool(string $toolName, array $args = [], int $maxChars = 14000): array
    {
        if (! class_exists(DB::class)) {
            throw ToolExecutionException::toolUnavailable('Laravel DB facade not available for native LibreNMS query.');
        }

        EnterpriseDbGuard::applyQueryTimeout((int) SettingsStore::get('sql_timeout_seconds', EnterpriseDbGuard::DEFAULT_SQL_TIMEOUT_SEC));

        if (in_array($toolName, ['device_graph', 'port_graph', 'sensor_graph'], true)) {
            return match ($toolName) {
                'device_graph' => $this->deviceGraph($args),
                'port_graph' => $this->portGraph($args),
                'sensor_graph' => $this->sensorGraph($args),
            };
        }

        $data = match ($toolName) {
            'devices_list' => $this->devicesList($args),
            'device_get' => $this->deviceGet($args),
            'device_ports' => $this->devicePorts($args),
            'port_get' => $this->portGet($args),
            'ports_search' => $this->portsSearch($args),
            'alerts_get' => $this->alertsGet($args),
            'alert_get_by_id' => $this->alertGetById($args),
            'alert_rules_list' => $this->alertRulesList($args),
            'logs_eventlog' => $this->logsEventlog($args),
            'logs_syslog' => $this->logsSyslog($args),
            'logs_alertlog' => $this->logsAlertlog($args),
            'sensors_list' => $this->sensorsList($args),
            'bgp_list' => $this->bgpList($args),
            'ospf_list' => $this->ospfList($args),
            'links_list' => $this->linksList($args),
            'fdb_search' => $this->fdbSearch($args),
            'arp_search' => $this->arpSearch($args),
            'vlans_list' => $this->vlansList($args),
            'nac_list' => $this->nacList($args),
            'device_outages' => $this->deviceOutages($args),
            'device_availability' => $this->deviceAvailability($args),
            'oxidized_list' => $this->oxidizedList($args),
            'oxidized_config_get' => $this->oxidizedConfigGet($args),
            'oxidized_config_search' => $this->oxidizedConfigSearch($args),
            'oxidized_versions' => $this->oxidizedVersions($args),
            'oxidized_diff' => $this->oxidizedDiff($args),
            'fleet_capacity_scan' => $this->fleetCapacityScan($args),
            'alert_noise_audit' => $this->alertNoiseAudit($args),
            'log_pattern_cluster' => $this->logPatternCluster($args),
            'blast_radius' => $this->blastRadius($args),
            'fleet_security_scan' => $this->fleetSecurityScan($args),
            'correlate_active_alerts' => $this->correlateActiveAlerts($args),
            'alert_rule_coverage_gap' => $this->alertRuleCoverageGap($args),
            'change_impact_correlation' => $this->changeImpactCorrelation($args),
            'oxidized_fleet_drift' => $this->oxidizedFleetDrift($args),
            'client_locate' => $this->clientLocate($args),
            'lan_path_trace' => (new LanPathTracer($this->allowedDeviceIds(), $this->user))->trace(
                (string) ($args['source'] ?? ''),
                (string) ($args['destination'] ?? ''),
                isset($args['vlan']) && is_numeric($args['vlan']) ? (int) $args['vlan'] : null
            ),
            'endpoint_diagnose' => (new LanDiagnosticsService($this->allowedDeviceIds()))->endpointDiagnose($args),
            'port_deep_diagnose' => (new LanDiagnosticsService($this->allowedDeviceIds()))->portDeepDiagnose($args),
            'aos_vc_diagnose' => (new LanDiagnosticsService($this->allowedDeviceIds()))->aosVcDiagnose($args),
            'vlan_consistency_audit' => (new LanDiagnosticsService($this->allowedDeviceIds()))->vlanConsistencyAudit($args),
            'storm_loop_investigate' => (new LanDiagnosticsService($this->allowedDeviceIds()))->stormLoopInvestigate($args),
            'optical_predictive_analysis' => (new OpticalAnalysisService($this->allowedDeviceIds()))->analyze($args),
            'change_snapshot_capture' => (new ChangeValidationService($this->allowedDeviceIds()))->capture($args),
            'change_snapshot_compare' => (new ChangeValidationService($this->allowedDeviceIds()))->compare($args),
            'change_snapshot_list' => (new ChangeValidationService($this->allowedDeviceIds()))->listSnapshots((int) ($args['limit'] ?? 20)),
            'incident_sync_and_list' => (new IncidentEngineService($this->allowedDeviceIds()))->syncFromLibreNms($args),
            'incident_get' => (new IncidentEngineService($this->allowedDeviceIds()))->getIncident((string) ($args['incident_id'] ?? '')) ?? ['error' => 'Incident not found.'],
            'incident_link_ticket' => (new IncidentEngineService($this->allowedDeviceIds()))->linkTicket(
                (string) ($args['incident_id'] ?? ''),
                (string) ($args['ticket_number'] ?? ''),
                (string) ($args['ticket_url'] ?? ''),
                (string) ($args['provider'] ?? 'servicenow'),
                ! empty($args['auto_create'])
            ),
            'incident_shift_handover' => (new IncidentEngineService($this->allowedDeviceIds()))->buildShiftHandover((int) ($args['hours'] ?? 12)),
            'incident_find_similar' => (new IncidentEngineService($this->allowedDeviceIds()))->findSimilar((string) ($args['query'] ?? ''), (int) ($args['limit'] ?? 10)),
            'site_health_audit' => (new RunbookDiagnosticsService($this->allowedDeviceIds()))->siteHealthAudit($args),
            'stp_topology_audit' => (new RunbookDiagnosticsService($this->allowedDeviceIds()))->stpTopologyAudit($args),
            'lacp_consistency_audit' => (new RunbookDiagnosticsService($this->allowedDeviceIds()))->lacpConsistencyAudit($args),
            'mac_flapping_audit' => (new RunbookDiagnosticsService($this->allowedDeviceIds()))->macFlappingAudit($args),
            'poe_fleet_audit' => (new RunbookDiagnosticsService($this->allowedDeviceIds()))->poeFleetAudit($args),
            default => throw ToolExecutionException::toolUnavailable("Unsupported native tool: {$toolName}"),
        };

        $text = is_string($data)
            ? $data
            : (json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');

        $truncated = false;
        if (strlen($text) > $maxChars) {
            $truncated = true;
            if (is_array($data)) {
                $trimmed = self::truncateArrayForBudget($data, $maxChars);
                $reEncoded = json_encode($trimmed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $text = (is_string($reEncoded) && strlen($reEncoded) <= $maxChars)
                    ? $reEncoded
                    : (mb_strcut($text, 0, max(200, $maxChars - 40), 'UTF-8')."\n...[truncated at {$maxChars} bytes]");
            } else {
                $text = mb_strcut($text, 0, max(200, $maxChars - 40), 'UTF-8')."\n...[truncated at {$maxChars} bytes]";
            }
        }

        return [
            'text' => $text,
            'images' => [],
            'isError' => false,
            'truncated' => $truncated,
        ];
    }

    /**
     * Returns null if user has full fleet access (admin/global_read/CLI),
     * or an explicit list of allowed device_ids for scoped users.
     *
     * @return array<int, int>|null
     */
    private function allowedDeviceIds(): ?array
    {
        if ($this->allowedLoaded) {
            return $this->allowedDeviceIds;
        }
        $this->allowedLoaded = true;

        if ($this->user === null || SettingsStore::isAdminUser($this->user)) {
            return $this->allowedDeviceIds = null;
        }
        if (method_exists($this->user, 'hasGlobalRead') && $this->user->hasGlobalRead()) {
            return $this->allowedDeviceIds = null;
        }
        if (class_exists(Device::class)) {
            try {
                $ids = Device::hasAccess($this->user)->pluck('device_id')->map(static fn ($v) => (int) $v)->all();

                return $this->allowedDeviceIds = $ids;
            } catch (Throwable) {
                return $this->allowedDeviceIds = [];
            }
        }

        return $this->allowedDeviceIds = null;
    }

    private function assertDeviceAllowed(int $deviceId): void
    {
        $allowed = $this->allowedDeviceIds();
        if ($allowed !== null && ! in_array($deviceId, $allowed, true)) {
            throw ToolExecutionException::forbidden("Access denied to device_id={$deviceId}.");
        }
    }

    /**
     * Truncates structured array payloads by trimming list items and long string values
     * cleanly before JSON serialization so UTF-8 and JSON structure stay valid.
     *
     * @param array<string|int, mixed> $data
     * @return array<string|int, mixed>
     */
    public static function truncateArrayForBudget(array $data, int $maxBytes): array
    {
        $copy = $data;
        foreach ($copy as $k => $v) {
            if (is_string($v) && strlen($v) > 2000) {
                $copy[$k] = mb_strcut($v, 0, 2000, 'UTF-8').'…[truncated]';
            } elseif (is_array($v) && count($v) > 12) {
                $copy[$k] = array_slice($v, 0, 12);
                $copy['_truncated_note'] = "Trimmed '{$k}' to fit {$maxBytes}-byte tool budget.";
            }
        }
        $copy['_truncated'] = true;

        return $copy;
    }

    /** @param mixed $qb */
    private function scopeByDevice($qb, string $column = 'device_id'): void
    {
        $allowed = $this->allowedDeviceIds();
        if ($allowed !== null) {
            if ($allowed === []) {
                $qb->whereRaw('1 = 0');
            } else {
                $qb->whereIn($column, $allowed);
            }
        }
    }

    /** @return array<string, mixed> */
    private function devicesList(array $args): array
    {
        $pg = EnterpriseDbGuard::normalizePagination($args, 50, 200);
        $qb = DB::table('devices')->select(self::SAFE_DEVICE_COLS);
        $this->scopeByDevice($qb, 'device_id');

        if (! empty($args['query'])) {
            $q = '%'.trim((string) $args['query']).'%';
            $qb->where(static function ($w) use ($q): void {
                $w->where('hostname', 'like', $q)
                    ->orWhere('sysName', 'like', $q)
                    ->orWhere('display', 'like', $q)
                    ->orWhere('hardware', 'like', $q)
                    ->orWhere('os', 'like', $q);
            });
        }
        if (! empty($args['os'])) {
            $qb->where('os', 'like', '%'.trim((string) $args['os']).'%');
        }
        if (isset($args['status']) && $args['status'] !== '') {
            $qb->where('status', (int) $args['status']);
        }

        $rows = EnterpriseDbGuard::monitored('devices_list', static fn () => $qb->orderBy('hostname')->offset($pg['offset'])->limit($pg['limit'])->get()->map(static fn ($r) => self::formatDeviceRow((array) $r))->all());

        return [
            'source' => 'native_db',
            'count' => count($rows),
            'pagination' => ['limit' => $pg['limit'], 'offset' => $pg['offset'], 'has_more' => count($rows) === $pg['limit']],
            'devices' => $rows,
        ];
    }

    /** @return array<string, mixed> */
    private function deviceGet(array $args): array
    {
        $qb = DB::table('devices')->select(self::SAFE_DEVICE_COLS);
        $this->scopeByDevice($qb, 'device_id');

        if (! empty($args['device_id'])) {
            $qb->where('device_id', (int) $args['device_id']);
        } elseif (! empty($args['hostname'])) {
            $h = trim((string) $args['hostname']);
            $qb->where(static function ($w) use ($h): void {
                $w->where('hostname', $h)->orWhere('sysName', $h)->orWhere('display', $h);
            });
        } else {
            throw new RuntimeException('device_get requires device_id or hostname.');
        }

        $row = $qb->first();
        if ($row === null) {
            return ['source' => 'native_db', 'found' => false, 'error' => 'Device not found or access denied.'];
        }

        $dev = self::formatDeviceRow((array) $row);
        if (! empty($dev['location_id'])) {
            $loc = DB::table('locations')->where('id', (int) $dev['location_id'])->value('location');
            $dev['location'] = is_string($loc) ? $loc : null;
        }

        return ['source' => 'native_db', 'found' => true, 'device' => $dev];
    }

    /** @return array<string, mixed> */
    private function devicePorts(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0) {
            throw new RuntimeException('device_ports requires a valid device_id.');
        }
        $this->assertDeviceAllowed($deviceId);

        $limit = max(1, min(300, (int) ($args['limit'] ?? 100)));
        $onlyIssues = ! empty($args['only_issues']);

        $hasDiscards = EnterpriseDbGuard::hasColumn('ports', 'ifInDiscards')
            && EnterpriseDbGuard::hasColumn('ports', 'ifOutDiscards');
        $cols = [
            'port_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifAdminStatus', 'ifOperStatus',
            'ifSpeed', 'ifInErrors', 'ifOutErrors', 'ifInErrors_delta', 'ifOutErrors_delta',
            'ifInOctets_rate', 'ifOutOctets_rate', 'ifVlan', 'ignore', 'disabled',
        ];
        if ($hasDiscards) {
            $cols[] = 'ifInDiscards';
            $cols[] = 'ifOutDiscards';
        }

        $qb = DB::table('ports')
            ->select($cols)
            ->where('device_id', $deviceId)
            ->where('deleted', 0);

        if ($onlyIssues) {
            $qb->where(static function ($w) use ($hasDiscards): void {
                $w->where(static function ($w2): void {
                    $w2->where('ifAdminStatus', 'up')->where('ifOperStatus', '!=', 'up');
                })
                    ->orWhere('ifInErrors_delta', '>', 0)
                    ->orWhere('ifOutErrors_delta', '>', 0)
                    ->orWhere('ifInErrors', '>', 100)
                    ->orWhere('ifOutErrors', '>', 100);
                if ($hasDiscards) {
                    $w->orWhere('ifInDiscards', '>', 100)
                        ->orWhere('ifOutDiscards', '>', 100);
                }
            });
        }

        $ports = $qb->orderByRaw('(COALESCE(ifInErrors_delta,0)+COALESCE(ifOutErrors_delta,0)) DESC, ifIndex ASC')
            ->limit($limit)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        $summary = [
            'total_returned' => count($ports),
            'up' => 0,
            'admin_up_oper_down' => 0,
            'with_errors' => 0,
        ];
        foreach ($ports as $p) {
            if (($p['ifOperStatus'] ?? '') === 'up') {
                $summary['up']++;
            } elseif (($p['ifAdminStatus'] ?? '') === 'up') {
                $summary['admin_up_oper_down']++;
            }
            if ((int) ($p['ifInErrors'] ?? 0) > 0 || (int) ($p['ifOutErrors'] ?? 0) > 0) {
                $summary['with_errors']++;
            }
        }

        return ['source' => 'native_db', 'device_id' => $deviceId, 'summary' => $summary, 'ports' => $ports];
    }

    /** @return array<string, mixed> */
    private function portGet(array $args): array
    {
        $portId = (int) ($args['port_id'] ?? 0);
        if ($portId <= 0) {
            throw new RuntimeException('port_get requires a valid port_id.');
        }
        $row = DB::table('ports')->where('port_id', $portId)->first();
        if ($row === null) {
            return ['source' => 'native_db', 'found' => false];
        }
        $this->assertDeviceAllowed((int) $row->device_id);

        return ['source' => 'native_db', 'found' => true, 'port' => (array) $row];
    }

    /** @return array<string, mixed> */
    private function portsSearch(array $args): array
    {
        $q = trim((string) ($args['query'] ?? ''));
        if ($q === '') {
            throw new RuntimeException('ports_search requires query.');
        }
        $limit = max(1, min(100, (int) ($args['limit'] ?? 40)));
        $like = '%'.$q.'%';

        $qb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select([
                'p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'p.ifDescr', 'p.ifAlias',
                'p.ifAdminStatus', 'p.ifOperStatus', 'p.ifSpeed', 'p.ifInErrors', 'p.ifOutErrors', 'p.port_descr_circuit',
            ])
            ->where('p.deleted', 0)
            ->where(static function ($w) use ($like): void {
                $w->where('p.ifAlias', 'like', $like)
                    ->orWhere('p.ifName', 'like', $like)
                    ->orWhere('p.ifDescr', 'like', $like)
                    ->orWhere('p.port_descr_circuit', 'like', $like);
            });
        $this->scopeByDevice($qb, 'p.device_id');

        $rows = $qb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'ports' => $rows];
    }

    /** @return array<string, mixed> */
    private function alertsGet(array $args): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 50)));
        $state = isset($args['state']) ? (int) $args['state'] : 1;

        $qb = DB::table('alerts as a')
            ->leftJoin('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->select([
                'a.id', 'a.device_id', 'd.hostname', 'a.rule_id', 'r.name as rule_name',
                'r.severity', 'a.state', 'a.timestamp', 'a.note', 'a.info',
            ])
            ->where('a.state', $state);

        $this->scopeByDevice($qb, 'a.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('a.device_id', (int) $args['device_id']);
        }

        $rows = $qb->orderByDesc('a.timestamp')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'state' => $state, 'count' => count($rows), 'alerts' => $rows];
    }

    /** @return array<string, mixed> */
    private function alertGetById(array $args): array
    {
        $id = (int) ($args['alert_id'] ?? $args['id'] ?? 0);
        if ($id <= 0) {
            throw new RuntimeException('alert_get_by_id requires alert_id.');
        }

        $row = DB::table('alerts as a')
            ->leftJoin('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->select([
                'a.id', 'a.device_id', 'd.hostname', 'a.rule_id', 'r.name as rule_name',
                'r.severity', 'r.query as rule_query', 'a.state', 'a.timestamp', 'a.note', 'a.info',
            ])
            ->where('a.id', $id)
            ->first();

        if ($row === null) {
            return ['source' => 'native_db', 'found' => false];
        }
        $this->assertDeviceAllowed((int) $row->device_id);

        return ['source' => 'native_db', 'found' => true, 'alert' => (array) $row];
    }

    /** @return array<string, mixed> */
    private function alertRulesList(array $args): array
    {
        $qb = DB::table('alert_rules')->select(['id', 'name', 'severity', 'disabled', 'query', 'notes']);
        if (! empty($args['query'])) {
            $qb->where('name', 'like', '%'.trim((string) $args['query']).'%');
        }
        if (! empty($args['only_enabled'])) {
            $qb->where('disabled', 0);
        }
        $rows = $qb->orderBy('name')->limit(100)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'rules' => $rows];
    }

    /** @return array<string, mixed> */
    private function logsEventlog(array $args): array
    {
        $limit = max(1, min(150, (int) ($args['limit'] ?? 60)));
        $hours = max(1, min(720, (int) ($args['hours'] ?? 24)));
        $since = date('Y-m-d H:i:s', time() - ($hours * 3600));

        $qb = DB::table('eventlog as e')
            ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
            ->select(['e.event_id', 'e.device_id', 'd.hostname', 'e.datetime', 'e.type', 'e.severity', 'e.message', 'e.username'])
            ->where('e.datetime', '>=', $since);

        $this->scopeByDevice($qb, 'e.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('e.device_id', (int) $args['device_id']);
        }

        $rows = $qb->orderByDesc('e.datetime')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'hours' => $hours, 'count' => count($rows), 'events' => $rows];
    }

    /** @return array<string, mixed> */
    private function logsSyslog(array $args): array
    {
        $limit = max(1, min(150, (int) ($args['limit'] ?? 60)));
        $hours = max(1, min(720, (int) ($args['hours'] ?? 24)));
        $since = date('Y-m-d H:i:s', time() - ($hours * 3600));

        $qb = DB::table('syslog as s')
            ->leftJoin('devices as d', 'd.device_id', '=', 's.device_id')
            ->select(['s.device_id', 'd.hostname', 's.timestamp', 's.level', 's.program', 's.tag', 's.msg'])
            ->where('s.timestamp', '>=', $since);

        $this->scopeByDevice($qb, 's.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('s.device_id', (int) $args['device_id']);
        }
        if (! empty($args['query'])) {
            $qb->where('s.msg', 'like', '%'.trim((string) $args['query']).'%');
        }

        $rows = $qb->orderByDesc('s.timestamp')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'hours' => $hours, 'count' => count($rows), 'syslog' => $rows];
    }

    /** @return array<string, mixed> */
    private function logsAlertlog(array $args): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 40)));
        $qb = DB::table('alert_log as al')
            ->leftJoin('devices as d', 'd.device_id', '=', 'al.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'al.rule_id')
            ->select(['al.id', 'al.device_id', 'd.hostname', 'al.rule_id', 'r.name as rule_name', 'al.state', 'al.time_logged']);

        $this->scopeByDevice($qb, 'al.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('al.device_id', (int) $args['device_id']);
        }

        $rows = $qb->orderByDesc('al.time_logged')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'alert_log' => $rows];
    }

    /** @return array<string, mixed> */
    private function sensorsList(array $args): array
    {
        $limit = max(1, min(200, (int) ($args['limit'] ?? 100)));
        $qb = DB::table('sensors as s')
            ->leftJoin('devices as d', 'd.device_id', '=', 's.device_id')
            ->select([
                's.sensor_id', 's.device_id', 'd.hostname', 's.sensor_class', 's.sensor_descr',
                's.sensor_current', 's.sensor_limit', 's.sensor_limit_warn', 's.sensor_limit_low', 's.sensor_limit_low_warn',
            ])
            ->where('s.sensor_deleted', 0);

        $this->scopeByDevice($qb, 's.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('s.device_id', (int) $args['device_id']);
        }
        if (! empty($args['sensor_class'])) {
            $qb->where('s.sensor_class', trim((string) $args['sensor_class']));
        }
        if (! empty($args['only_abnormal'])) {
            $qb->where(static function ($w): void {
                $w->whereRaw('(s.sensor_limit IS NOT NULL AND s.sensor_current > s.sensor_limit)')
                    ->orWhereRaw('(s.sensor_limit_low IS NOT NULL AND s.sensor_current < s.sensor_limit_low)')
                    ->orWhereRaw('(s.sensor_limit_warn IS NOT NULL AND s.sensor_current > s.sensor_limit_warn)')
                    ->orWhereRaw('(s.sensor_limit_low_warn IS NOT NULL AND s.sensor_current < s.sensor_limit_low_warn)');
            });
        }

        $rows = $qb->orderBy('s.sensor_class')->orderBy('s.sensor_descr')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'sensors' => $rows];
    }

    /** @return array<string, mixed> */
    private function bgpList(array $args): array
    {
        $limit = max(1, min(150, (int) ($args['limit'] ?? 80)));
        $qb = DB::table('bgpPeers as b')
            ->leftJoin('devices as d', 'd.device_id', '=', 'b.device_id')
            ->select([
                'b.bgpPeer_id', 'b.device_id', 'd.hostname', 'b.bgpPeerIdentifier', 'b.bgpPeerRemoteAs',
                'b.astext', 'b.bgpPeerState', 'b.bgpPeerAdminStatus', 'b.bgpPeerDescr', 'b.bgpPeerLastErrorText',
            ]);

        $this->scopeByDevice($qb, 'b.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('b.device_id', (int) $args['device_id']);
        }
        if (! empty($args['only_down'])) {
            $qb->where('b.bgpPeerState', '!=', 'established');
        }

        $rows = $qb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'bgp_peers' => $rows];
    }

    /** @return array<string, mixed> */
    private function ospfList(array $args): array
    {
        $limit = max(1, min(150, (int) ($args['limit'] ?? 80)));
        $qb = DB::table('ospf_nbrs as o')
            ->leftJoin('devices as d', 'd.device_id', '=', 'o.device_id')
            ->select(['o.id', 'o.device_id', 'd.hostname', 'o.ospfNbrRtrId', 'o.ospfNbrIpAddr', 'o.ospfNbrState', 'o.ospfNbrEvents']);

        $this->scopeByDevice($qb, 'o.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('o.device_id', (int) $args['device_id']);
        }

        $rows = $qb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'ospf_neighbors' => $rows];
    }

    /** @return array<string, mixed> */
    private function linksList(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0) {
            throw new RuntimeException('links_list requires device_id.');
        }
        $this->assertDeviceAllowed($deviceId);
        $limit = max(1, min(150, (int) ($args['limit'] ?? 100)));

        $rows = DB::table('links as l')
            ->leftJoin('ports as lp', 'lp.port_id', '=', 'l.local_port_id')
            ->select([
                'l.id', 'l.protocol', 'lp.ifName as local_port', 'l.remote_device_id',
                'l.remote_hostname', 'l.remote_port', 'l.remote_platform', 'l.active',
            ])
            ->where('l.local_device_id', $deviceId)
            ->where('l.active', 1)
            ->limit($limit)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        return ['source' => 'native_db', 'device_id' => $deviceId, 'count' => count($rows), 'links' => $rows];
    }

    /** @return array<string, mixed> */
    private function fdbSearch(array $args): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 50)));
        $qb = DB::table('ports_fdb as f')
            ->leftJoin('devices as d', 'd.device_id', '=', 'f.device_id')
            ->leftJoin('ports as p', 'p.port_id', '=', 'f.port_id')
            ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
            ->select(['f.device_id', 'd.hostname', 'f.port_id', 'p.ifName', 'p.ifAlias', 'f.mac_address', 'v.vlan_vlan as vlan', 'f.updated_at']);

        $this->scopeByDevice($qb, 'f.device_id');
        if (! empty($args['mac'])) {
            $cleanMac = strtolower((string) preg_replace('/[^a-fA-F0-9]/', '', (string) $args['mac']));
            $qb->where('f.mac_address', 'like', '%'.$cleanMac.'%');
        }
        if (! empty($args['device_id'])) {
            $qb->where('f.device_id', (int) $args['device_id']);
        }

        $rows = $qb->orderByDesc('f.updated_at')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'fdb' => $rows];
    }

    /** @return array<string, mixed> */
    private function arpSearch(array $args): array
    {
        $limit = max(1, min(100, (int) ($args['limit'] ?? 50)));
        $qb = DB::table('ipv4_mac as a')
            ->leftJoin('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('ports as p', 'p.port_id', '=', 'a.port_id')
            ->select(['a.device_id', 'd.hostname', 'a.port_id', 'p.ifName', 'a.ipv4_address', 'a.mac_address', 'a.context_name']);

        $this->scopeByDevice($qb, 'a.device_id');
        if (! empty($args['ip'])) {
            $qb->where('a.ipv4_address', 'like', '%'.trim((string) $args['ip']).'%');
        }
        if (! empty($args['mac'])) {
            $cleanMac = strtolower((string) preg_replace('/[^a-fA-F0-9]/', '', (string) $args['mac']));
            $qb->where('a.mac_address', 'like', '%'.$cleanMac.'%');
        }
        if (! empty($args['device_id'])) {
            $qb->where('a.device_id', (int) $args['device_id']);
        }

        $rows = $qb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'arp' => $rows];
    }

    /** @return array<string, mixed> */
    private function vlansList(array $args): array
    {
        $limit = max(1, min(200, (int) ($args['limit'] ?? 100)));
        $qb = DB::table('vlans as v')
            ->leftJoin('devices as d', 'd.device_id', '=', 'v.device_id')
            ->select(['v.device_id', 'd.hostname', 'v.vlan_vlan as vlan', 'v.vlan_name', 'v.vlan_state']);

        $this->scopeByDevice($qb, 'v.device_id');
        if (! empty($args['device_id'])) {
            $qb->where('v.device_id', (int) $args['device_id']);
        }
        if (! empty($args['vlan'])) {
            $qb->where('v.vlan_vlan', (int) $args['vlan']);
        }

        $rows = $qb->orderBy('v.vlan_vlan')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'vlans' => $rows];
    }

    /** @return array<string, mixed> */
    private function nacList(array $args): array
    {
        if (! Schema::hasTable('ports_nac')) {
            return ['source' => 'native_db', 'count' => 0, 'nac_clients' => []];
        }

        $limit = max(1, min(200, (int) ($args['limit'] ?? 100)));
        $includeHistorical = ! empty($args['include_historical']);

        $qb = DB::table('ports_nac as n')
            ->leftJoin('devices as d', 'd.device_id', '=', 'n.device_id')
            ->leftJoin('ports as p', 'p.port_id', '=', 'n.port_id')
            ->select([
                'n.ports_nac_id', 'n.device_id', 'd.hostname', 'n.port_id', 'p.ifName', 'p.ifAlias',
                'n.username', 'n.mac_address', 'n.ip_address', 'n.vlan', 'n.domain', 'n.host_mode',
                'n.method', 'n.authc_status', 'n.authz_status', 'n.authz_by', 'n.timeout',
                'n.time_left', 'n.time_elapsed', 'n.historical', 'n.updated_at',
            ]);

        $this->scopeByDevice($qb, 'n.device_id');
        if (! $includeHistorical) {
            $qb->where('n.historical', 0);
        }
        if (! empty($args['device_id'])) {
            $qb->where('n.device_id', (int) $args['device_id']);
        }
        if (! empty($args['mac'])) {
            $cleanMac = strtolower((string) preg_replace('/[^a-fA-F0-9]/', '', (string) $args['mac']));
            $qb->where('n.mac_address', 'like', '%'.$cleanMac.'%');
        }
        if (! empty($args['username'])) {
            $qb->where('n.username', 'like', '%'.trim((string) $args['username']).'%');
        }

        $rows = $qb->orderByDesc('n.updated_at')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        return ['source' => 'native_db', 'count' => count($rows), 'nac_clients' => $rows];
    }

    /** @return array<string, mixed> */
    private function deviceOutages(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0) {
            throw new RuntimeException('device_outages requires device_id.');
        }
        $this->assertDeviceAllowed($deviceId);
        $limit = max(1, min(100, (int) ($args['limit'] ?? 30)));

        if (! Schema::hasTable('device_outages')) {
            return ['source' => 'native_db', 'device_id' => $deviceId, 'outages' => []];
        }

        $total = DB::table('device_outages')->where('device_id', $deviceId)->count();
        $rows = DB::table('device_outages')
            ->where('device_id', $deviceId)
            ->orderByDesc('going_down')
            ->limit($limit)
            ->get()
            ->map(static function ($r): array {
                $down = (int) ($r->going_down ?? 0);
                $up = isset($r->up_again) ? (int) $r->up_again : null;

                return [
                    'going_down' => $down > 0 ? gmdate('c', $down) : null,
                    'up_again' => ($up !== null && $up > 0) ? gmdate('c', $up) : null,
                    'duration_sec' => ($up !== null && $up > $down) ? ($up - $down) : null,
                ];
            })
            ->all();

        return ['source' => 'native_db', 'device_id' => $deviceId, 'total_outages' => $total, 'recent_outages' => $rows];
    }

    /** @return array<string, mixed> */
    private function deviceAvailability(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0) {
            throw new RuntimeException('device_availability requires device_id.');
        }
        $this->assertDeviceAllowed($deviceId);

        $rows = DB::table('availability')
            ->where('device_id', $deviceId)
            ->orderBy('duration')
            ->get()
            ->map(static fn ($r): array => [
                'duration_sec' => (int) ($r->duration ?? 0),
                'availability_perc' => round((float) ($r->availability_perc ?? 0), 4),
            ])
            ->all();

        return ['source' => 'native_db', 'device_id' => $deviceId, 'availability' => $rows];
    }

    /** @return array<string, mixed> */
    private function oxidizedList(array $args): array
    {
        $baseUrl = $this->oxidizedBaseUrl();
        $json = $this->httpGet($baseUrl.'/nodes.json');
        $nodes = json_decode($json, true);
        if (! is_array($nodes)) {
            throw new RuntimeException('Oxidized /nodes.json did not return a JSON array.');
        }

        $q = strtolower(trim((string) ($args['query'] ?? '')));
        $onlyFailed = ! empty($args['only_failed']);
        $filtered = [];
        foreach ($nodes as $n) {
            if (! is_array($n)) {
                continue;
            }
            $name = (string) ($n['name'] ?? '');
            $status = (string) ($n['status'] ?? ($n['last']['status'] ?? 'unknown'));
            if ($q !== '' && ! str_contains(strtolower($name), $q)) {
                continue;
            }
            if ($onlyFailed && strtolower($status) === 'success') {
                continue;
            }
            $filtered[] = [
                'name' => $name,
                'full_name' => (string) ($n['full_name'] ?? $name),
                'ip' => (string) ($n['ip'] ?? ''),
                'group' => (string) ($n['group'] ?? ''),
                'model' => (string) ($n['model'] ?? ''),
                'status' => $status,
                'last_end' => (string) ($n['last']['end'] ?? ($n['time'] ?? '')),
            ];
            if (count($filtered) >= 150) {
                break;
            }
        }

        return ['source' => 'native_oxidized', 'count' => count($filtered), 'nodes' => $filtered];
    }

    private function oxidizedConfigGet(array $args): string
    {
        $baseUrl = $this->oxidizedBaseUrl();
        $hostname = trim((string) ($args['hostname'] ?? ''));

        if (! empty($args['device_id'])) {
            $deviceId = (int) $args['device_id'];
            $this->assertDeviceAllowed($deviceId);
            $row = DB::table('devices')->select(['hostname', 'sysName'])->where('device_id', $deviceId)->first();
            if ($row !== null && $hostname === '') {
                $hostname = (string) ($row->hostname ?: $row->sysName);
            }
        }
        if ($hostname === '') {
            throw new RuntimeException('oxidized_config_get requires device_id or hostname.');
        }

        $rawCfg = '';
        // Try direct fetch; if Oxidized groups nodes, resolve full_name via /node/show/<host>?format=json
        try {
            $infoJson = $this->httpGet($baseUrl.'/node/show/'.rawurlencode($hostname).'?format=json');
            $info = json_decode($infoJson, true);
            if (is_array($info) && ! empty($info['full_name'])) {
                $cfg = $this->httpGet($baseUrl.'/node/fetch/'.str_replace('%2F', '/', rawurlencode((string) $info['full_name'])));
                if (trim($cfg) !== '') {
                    $rawCfg = $cfg;
                }
            }
        } catch (Throwable) {
            // Fall through to direct /node/fetch/<hostname>
        }

        if ($rawCfg === '') {
            $rawCfg = $this->httpGet($baseUrl.'/node/fetch/'.rawurlencode($hostname));
        }

        // Avoid sending entire multi-thousand-line switch configs to the LLM
        $focus = trim((string) ($args['section'] ?? ($args['focus'] ?? '')));
        $excerpt = EnterpriseDbGuard::smartConfigExcerpt($rawCfg, $focus, 9000);

        return $excerpt['excerpt'];
    }

    /** @return array<string, mixed> */
    private function oxidizedConfigSearch(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new RuntimeException('oxidized_config_search requires query.');
        }
        $baseUrl = $this->oxidizedBaseUrl();
        $json = $this->httpGet($baseUrl.'/nodes/conf_search?format=json&search_in_conf_textbox='.rawurlencode($query));
        $matches = json_decode($json, true);

        return [
            'source' => 'native_oxidized',
            'query' => $query,
            'matches' => is_array($matches) ? array_slice($matches, 0, 50) : [],
        ];
    }

    private function oxidizedBaseUrl(): string
    {
        if (class_exists(Oxidized::class) && ! Oxidized::isConfigured()) {
            throw new RuntimeException('Oxidized is not enabled in LibreNMS config.');
        }
        $url = class_exists(LibrenmsConfig::class) ? trim((string) (LibrenmsConfig::get('oxidized.url') ?? '')) : '';
        if ($url === '') {
            throw new RuntimeException('LibreNMS oxidized.url is not configured.');
        }

        return rtrim($url, '/');
    }

    private function httpGet(string $url): string
    {
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Unable to initialize cURL for Oxidized.');
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $err !== '' || $code >= 400) {
            throw new RuntimeException("Oxidized HTTP {$code}: ".($err ?: substr((string) $body, 0, 160)));
        }

        return (string) $body;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatDeviceRow(array $row): array
    {
        if (isset($row['ip']) && is_string($row['ip']) && strlen($row['ip']) === 4) {
            $unpacked = @inet_ntop($row['ip']);
            if ($unpacked !== false) {
                $row['ip'] = $unpacked;
            }
        } elseif (isset($row['ip']) && is_string($row['ip']) && strlen($row['ip']) === 16) {
            $unpacked = @inet_ntop($row['ip']);
            if ($unpacked !== false) {
                $row['ip'] = $unpacked;
            }
        }

        return $row;
    }

    /**
     * Parses relative time strings (-6h, -24h, -7d, -30d, -1y) or Unix timestamps.
     */
    public static function parseRelativeTime(string|int $value, int $defaultSecondsAgo = 86400): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        $raw = trim((string) $value);
        if ($raw === '') {
            return time() - $defaultSecondsAgo;
        }
        if (ctype_digit($raw)) {
            return (int) $raw;
        }
        if (preg_match('/^-?(\d+)\s*([smhdwy])$/i', $raw, $m) === 1) {
            $num = (int) $m[1];
            $unit = strtolower($m[2]);
            $mult = match ($unit) {
                's' => 1,
                'm' => 60,
                'h' => 3600,
                'd' => 86400,
                'w' => 604800,
                'y' => 31536000,
                default => 3600,
            };

            return time() - max(60, $num * $mult);
        }
        $ts = strtotime($raw);

        return $ts !== false ? $ts : (time() - $defaultSecondsAgo);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, array{mimeType: string, data: string}>, isError: bool, truncated: bool}
     */
    private function deviceGraph(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0 && ! empty($args['hostname'])) {
            $h = trim((string) $args['hostname']);
            $deviceId = (int) (DB::table('devices')->where('hostname', $h)->orWhere('sysName', $h)->orWhere('display', $h)->value('device_id') ?? 0);
        }
        if ($deviceId <= 0) {
            throw new RuntimeException('device_graph requires a valid device_id or hostname.');
        }
        $this->assertDeviceAllowed($deviceId);

        $type = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($args['graph_type'] ?? 'device_bits')) ?: 'device_bits';
        if (! str_starts_with($type, 'device_')) {
            $type = 'device_'.$type;
        }

        return $this->renderRrdGraph([
            'type' => $type,
            'device' => $deviceId,
            'from' => self::parseRelativeTime($args['from'] ?? '-24h'),
            'to' => time(),
            'width' => max(280, min(1200, (int) ($args['width'] ?? 520))),
            'height' => max(120, min(600, (int) ($args['height'] ?? 170))),
            'graph_type' => 'png',
        ], "Device #{$deviceId} ({$type})");
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, array{mimeType: string, data: string}>, isError: bool, truncated: bool}
     */
    private function portGraph(array $args): array
    {
        $portId = (int) ($args['port_id'] ?? 0);
        $row = null;
        if ($portId > 0) {
            $row = DB::table('ports')->select(['port_id', 'device_id', 'ifName', 'ifDescr'])->where('port_id', $portId)->first();
        } elseif (! empty($args['ifname']) || ! empty($args['ifName'])) {
            $ifn = trim((string) ($args['ifname'] ?? $args['ifName'] ?? ''));
            $devId = (int) ($args['device_id'] ?? 0);
            if ($devId <= 0 && ! empty($args['hostname'])) {
                $h = trim((string) $args['hostname']);
                $devId = (int) (DB::table('devices')->where('hostname', $h)->orWhere('sysName', $h)->orWhere('display', $h)->value('device_id') ?? 0);
            }
            if ($devId > 0 && $ifn !== '') {
                $row = DB::table('ports')
                    ->select(['port_id', 'device_id', 'ifName', 'ifDescr'])
                    ->where('device_id', $devId)
                    ->where('deleted', 0)
                    ->where(static function ($w) use ($ifn): void {
                        $w->where('ifName', $ifn)->orWhere('ifDescr', $ifn);
                    })
                    ->first();
                if ($row !== null) {
                    $portId = (int) $row->port_id;
                }
            }
        }
        if ($row === null || $portId <= 0) {
            throw new RuntimeException('port_graph requires a valid port_id (or hostname + ifname).');
        }
        $this->assertDeviceAllowed((int) $row->device_id);

        $type = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($args['graph_type'] ?? 'port_bits')) ?: 'port_bits';
        if (! str_starts_with($type, 'port_')) {
            $type = 'port_'.$type;
        }
        $label = (string) ($row->ifName ?: $row->ifDescr ?: ('Port #'.$portId));

        return $this->renderRrdGraph([
            'type' => $type,
            'id' => $portId,
            'device' => (int) $row->device_id,
            'from' => self::parseRelativeTime($args['from'] ?? '-24h'),
            'to' => time(),
            'width' => max(280, min(1200, (int) ($args['width'] ?? 520))),
            'height' => max(120, min(600, (int) ($args['height'] ?? 170))),
            'graph_type' => 'png',
        ], "Port {$label} (#{$portId}, {$type})");
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, images: array<int, array{mimeType: string, data: string}>, isError: bool, truncated: bool}
     */
    private function sensorGraph(array $args): array
    {
        $sensorId = (int) ($args['sensor_id'] ?? 0);
        if ($sensorId <= 0) {
            throw new RuntimeException('sensor_graph requires a valid sensor_id.');
        }
        $row = DB::table('sensors')->select(['device_id', 'sensor_class', 'sensor_descr'])->where('sensor_id', $sensorId)->first();
        if ($row === null) {
            throw new RuntimeException("Sensor #{$sensorId} not found.");
        }
        $this->assertDeviceAllowed((int) $row->device_id);

        $cls = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($row->sensor_class ?? 'temperature')) ?: 'temperature';
        $type = 'sensor_'.$cls;
        $descr = (string) ($row->sensor_descr ?? ('Sensor #'.$sensorId));

        return $this->renderRrdGraph([
            'type' => $type,
            'id' => $sensorId,
            'device' => (int) $row->device_id,
            'from' => self::parseRelativeTime($args['from'] ?? '-24h'),
            'to' => time(),
            'width' => max(280, min(1200, (int) ($args['width'] ?? 520))),
            'height' => max(120, min(600, (int) ($args['height'] ?? 170))),
            'graph_type' => 'png',
        ], "Sensor {$descr} (#{$sensorId}, {$type})");
    }

    /**
     * @param array<string, mixed> $vars
     * @return array{text: string, images: array<int, array{mimeType: string, data: string, url?: string}>, isError: bool, truncated: bool}
     */
    private function renderRrdGraph(array $vars, string $label): array
    {
        $b64 = '';
        $mime = 'image/png';

        // 1. LibreNMS 26.x+ native Graph::get()
        if (class_exists(Graph::class) && method_exists(Graph::class, 'get')) {
            try {
                $graph = Graph::get($vars);
                $b64 = (string) $graph->base64();
                $mime = (string) ($graph->contentType() ?: 'image/png');
            } catch (Throwable) {
                $b64 = '';
            }
        }

        // 2. Older LibreNMS Graph::getImage()
        if ($b64 === '' && class_exists(Graph::class) && method_exists(Graph::class, 'getImage')) {
            try {
                $graph = Graph::getImage($vars);
                $b64 = (string) $graph->base64();
                $mime = (string) ($graph->contentType() ?: 'image/png');
            } catch (Throwable) {
                $b64 = '';
            }
        }

        // 3. Universal internal Laravel sub-request to /graph (and legacy /graph.php)
        if ($b64 === '' && function_exists('app') && class_exists(\Illuminate\Http\Request::class)) {
            $subVars = $vars;
            unset($subVars['graph_type']);
            foreach (['/graph', '/graph.php'] as $graphPath) {
                try {
                    $subReq = \Illuminate\Http\Request::create($graphPath, 'GET', $subVars);
                    $resp = app()->handle($subReq);
                    $ct = strtolower((string) $resp->headers->get('Content-Type', ''));
                    $raw = (string) $resp->getContent();
                    if ($resp->getStatusCode() === 200 && $raw !== '' && (str_contains($ct, 'image/') || str_starts_with($raw, "\x89PNG") || str_contains($raw, '<svg'))) {
                        $b64 = base64_encode($raw);
                        $mime = str_contains($ct, 'svg') || str_contains($raw, '<svg') ? 'image/svg+xml' : 'image/png';
                        break;
                    }
                } catch (Throwable) {
                    $b64 = '';
                }
            }
        }

        // 4. Guaranteed browser-session fallback URL (/graph?...)
        $urlVars = $vars;
        unset($urlVars['graph_type']);
        $graphUrl = '/graph?'.http_build_query($urlVars);
        $imgPayload = $b64 !== ''
            ? ['mimeType' => $mime, 'data' => $b64, 'url' => $graphUrl]
            : ['mimeType' => 'image/svg+xml', 'data' => '', 'url' => $graphUrl];

        $meta = json_encode([
            'source' => $b64 !== '' ? 'native_rrd' : 'native_rrd_url',
            'rendered' => true,
            'label' => $label,
            'type' => $vars['type'] ?? '',
            'from' => gmdate('c', (int) ($vars['from'] ?? time())),
            'to' => gmdate('c', (int) ($vars['to'] ?? time())),
            'note' => 'Graph image has been attached and will render automatically at the top of your reply. Do NOT write Markdown ![](...) image tags.',
        ], JSON_UNESCAPED_SLASHES) ?: '{"rendered":true}';

        return [
            'text' => $meta,
            'images' => [$imgPayload],
            'isError' => false,
            'truncated' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function fleetCapacityScan(array $args): array
    {
        $limit = max(5, min(50, (int) ($args['limit'] ?? 20)));
        $utilThreshold = max(10, min(99, (int) ($args['util_threshold_pct'] ?? 65)));
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : null;
        if ($deviceId !== null) {
            $this->assertDeviceAllowed($deviceId);
        }

        // 1. Failing / marginal optical transceivers (dBm within 2 dB of low limit or below threshold)
        $opticsQb = DB::table('sensors as s')
            ->join('devices as d', 'd.device_id', '=', 's.device_id')
            ->select(['s.sensor_id', 's.device_id', 'd.hostname', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low', 's.sensor_limit_low_warn'])
            ->where('s.sensor_deleted', 0)
            ->where('s.sensor_class', 'dbm')
            ->where('s.sensor_current', '>', -100) // exclude invalid/unplugged -2147483 readings
            ->where(static function ($w): void {
                $w->whereRaw('(s.sensor_limit_low_warn IS NOT NULL AND s.sensor_current <= s.sensor_limit_low_warn + 2)')
                    ->orWhereRaw('(s.sensor_limit_low IS NOT NULL AND s.sensor_current <= s.sensor_limit_low + 3)');
            });
        $this->scopeByDevice($opticsQb, 's.device_id');
        if ($deviceId !== null) {
            $opticsQb->where('s.device_id', $deviceId);
        }
        $failingOptics = $opticsQb->orderBy('s.sensor_current')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 2. High-utilization interfaces (> utilThreshold% of ifSpeed)
        $portsQb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select([
                'p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'p.ifAlias', 'p.ifSpeed',
                'p.ifInOctets_rate', 'p.ifOutOctets_rate',
                DB::raw('ROUND(GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 800 / p.ifSpeed, 1) as util_pct'),
            ])
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up')
            ->where('p.ifSpeed', '>', 0)
            ->whereRaw('GREATEST(COALESCE(p.ifInOctets_rate,0), COALESCE(p.ifOutOctets_rate,0)) * 800 / p.ifSpeed >= ?', [$utilThreshold]);
        $this->scopeByDevice($portsQb, 'p.device_id');
        if ($deviceId !== null) {
            $portsQb->where('p.device_id', $deviceId);
        }
        $hotPorts = $portsQb->orderByDesc('util_pct')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 3. Ports with active error deltas right now
        $errQb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'p.ifAlias', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInErrors', 'p.ifOutErrors'])
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up')
            ->whereRaw('(COALESCE(p.ifInErrors_delta,0) > 0 OR COALESCE(p.ifOutErrors_delta,0) > 0)');
        $this->scopeByDevice($errQb, 'p.device_id');
        if ($deviceId !== null) {
            $errQb->where('p.device_id', $deviceId);
        }
        $activeErrorPorts = $errQb->orderByRaw('(COALESCE(p.ifInErrors_delta,0)+COALESCE(p.ifOutErrors_delta,0)) DESC')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 4. High storage & mempool usage (>= 80%)
        $highStorage = [];
        if (Schema::hasTable('storage')) {
            $stQb = DB::table('storage as st')
                ->join('devices as d', 'd.device_id', '=', 'st.device_id')
                ->select(['st.device_id', 'd.hostname', 'st.storage_descr', 'st.storage_perc', 'st.storage_perc_warn'])
                ->where('st.storage_perc', '>=', 80);
            $this->scopeByDevice($stQb, 'st.device_id');
            if ($deviceId !== null) {
                $stQb->where('st.device_id', $deviceId);
            }
            $highStorage = $stQb->orderByDesc('st.storage_perc')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();
        }

        $highMemory = [];
        if (Schema::hasTable('mempools')) {
            $mpQb = DB::table('mempools as m')
                ->join('devices as d', 'd.device_id', '=', 'm.device_id')
                ->select(['m.device_id', 'd.hostname', 'm.mempool_descr', 'm.mempool_perc', 'm.mempool_perc_warn'])
                ->where('m.mempool_deleted', 0)
                ->where('m.mempool_perc', '>=', 80);
            $this->scopeByDevice($mpQb, 'm.device_id');
            if ($deviceId !== null) {
                $mpQb->where('m.device_id', $deviceId);
            }
            $highMemory = $mpQb->orderByDesc('m.mempool_perc')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();
        }

        return [
            'source' => 'native_db',
            'util_threshold_pct' => $utilThreshold,
            'failing_or_marginal_optics' => $failingOptics,
            'high_utilization_ports' => $hotPorts,
            'active_error_ports' => $activeErrorPorts,
            'high_storage_usage' => $highStorage,
            'high_memory_usage' => $highMemory,
        ];
    }

    /** @return array<string, mixed> */
    private function oxidizedVersions(array $args): array
    {
        $baseUrl = $this->oxidizedBaseUrl();
        $nodeFull = $this->resolveOxidizedFullName($baseUrl, $args);
        $limit = max(1, min(30, (int) ($args['limit'] ?? 10)));

        $json = $this->httpGet($baseUrl.'/node/version?node_full='.rawurlencode($nodeFull).'&format=json');
        $versions = json_decode($json, true);
        if (! is_array($versions)) {
            throw new RuntimeException('Oxidized did not return version history (git versioning may be disabled).');
        }

        $out = [];
        foreach (array_slice($versions, 0, $limit) as $v) {
            if (! is_array($v)) {
                continue;
            }
            $out[] = [
                'oid' => (string) ($v['oid'] ?? ''),
                'date' => (string) ($v['date'] ?? ''),
                'time' => (string) ($v['time'] ?? ''),
                'author' => is_array($v['author'] ?? null) ? (string) ($v['author']['name'] ?? '') : (string) ($v['author'] ?? ''),
                'message' => (string) ($v['message'] ?? ''),
            ];
        }

        return ['source' => 'native_oxidized', 'node_full' => $nodeFull, 'count' => count($out), 'versions' => $out];
    }

    /** @return array<string, mixed> */
    private function oxidizedDiff(array $args): array
    {
        $baseUrl = $this->oxidizedBaseUrl();
        $nodeFull = $this->resolveOxidizedFullName($baseUrl, $args);
        $parts = explode('/', $nodeFull, 2);
        $group = count($parts) === 2 ? $parts[0] : '';
        $node = count($parts) === 2 ? $parts[1] : $parts[0];

        $oid = trim((string) ($args['oid'] ?? ''));
        $oid2 = trim((string) ($args['oid2'] ?? ''));

        if ($oid === '' || $oid2 === '') {
            $ver = $this->oxidizedVersions(['hostname' => $node, 'device_id' => $args['device_id'] ?? null, 'limit' => 5]);
            $list = (array) ($ver['versions'] ?? []);
            if (count($list) < 2) {
                return [
                    'source' => 'native_oxidized',
                    'node_full' => $nodeFull,
                    'has_diff' => false,
                    'note' => 'Fewer than 2 config versions exist in Oxidized for this device.',
                ];
            }
            if ($oid === '') {
                $oid = (string) ($list[0]['oid'] ?? '');
            }
            if ($oid2 === '') {
                $oid2 = (string) ($list[1]['oid'] ?? '');
            }
        }

        $qs = http_build_query([
            'node' => $node,
            'group' => $group,
            'oid' => $oid,
            'oid2' => $oid2,
            'format' => 'text',
        ]);
        $diffText = $this->httpGet($baseUrl.'/node/version/diffs?'.$qs);

        return [
            'source' => 'native_oxidized',
            'node_full' => $nodeFull,
            'oid_new' => $oid,
            'oid_old' => $oid2,
            'has_diff' => trim($diffText) !== '',
            'diff' => trim($diffText) !== '' ? $diffText : '(no differences between selected versions)',
        ];
    }

    /** @param array<string, mixed> $args */
    private function resolveOxidizedFullName(string $baseUrl, array $args): string
    {
        $hostname = trim((string) ($args['hostname'] ?? ''));
        if (! empty($args['device_id'])) {
            $deviceId = (int) $args['device_id'];
            $this->assertDeviceAllowed($deviceId);
            $row = DB::table('devices')->select(['hostname', 'sysName'])->where('device_id', $deviceId)->first();
            if ($row !== null && $hostname === '') {
                $hostname = (string) ($row->hostname ?: $row->sysName);
            }
        }
        if ($hostname === '') {
            throw new RuntimeException('device_id or hostname is required for Oxidized lookup.');
        }

        try {
            $infoJson = $this->httpGet($baseUrl.'/node/show/'.rawurlencode($hostname).'?format=json');
            $info = json_decode($infoJson, true);
            if (is_array($info) && ! empty($info['full_name'])) {
                return (string) $info['full_name'];
            }
        } catch (Throwable) {
            // Fall through to raw hostname
        }

        return $hostname;
    }

    /** @return array<string, mixed> */
    private function alertNoiseAudit(array $args): array
    {
        $days = max(1, min(90, (int) ($args['days'] ?? 30)));
        $limit = max(5, min(30, (int) ($args['limit'] ?? 15)));
        $since = date('Y-m-d H:i:s', time() - ($days * 86400));

        // 1. Noisiest alert rules
        $rulesQb = DB::table('alert_log as al')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'al.rule_id')
            ->select([
                'al.rule_id',
                'r.name as rule_name',
                'r.severity',
                DB::raw('COUNT(*) as total_events'),
                DB::raw('SUM(CASE WHEN al.state = 1 THEN 1 ELSE 0 END) as fires'),
                DB::raw('COUNT(DISTINCT al.device_id) as affected_devices'),
            ])
            ->where('al.time_logged', '>=', $since)
            ->groupBy('al.rule_id', 'r.name', 'r.severity');
        $this->scopeByDevice($rulesQb, 'al.device_id');
        $noisyRules = $rulesQb->orderByDesc('total_events')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 2. Noisiest devices
        $devQb = DB::table('alert_log as al')
            ->leftJoin('devices as d', 'd.device_id', '=', 'al.device_id')
            ->select([
                'al.device_id',
                'd.hostname',
                DB::raw('COUNT(*) as total_events'),
                DB::raw('SUM(CASE WHEN al.state = 1 THEN 1 ELSE 0 END) as fires'),
            ])
            ->where('al.time_logged', '>=', $since)
            ->groupBy('al.device_id', 'd.hostname');
        $this->scopeByDevice($devQb, 'al.device_id');
        $noisyDevices = $devQb->orderByDesc('total_events')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 3. Blind spots: down BGP peers & active-error ports on devices with 0 active alerts
        $activeAlertDevIds = DB::table('alerts')->where('state', 1)->pluck('device_id')->unique()->all();

        $downBgpQb = DB::table('bgpPeers as b')
            ->join('devices as d', 'd.device_id', '=', 'b.device_id')
            ->select(['b.device_id', 'd.hostname', 'b.bgpPeerIdentifier', 'b.bgpPeerRemoteAs', 'b.bgpPeerState'])
            ->where('b.bgpPeerState', '!=', 'established')
            ->where('b.bgpPeerAdminStatus', 'start');
        $this->scopeByDevice($downBgpQb, 'b.device_id');
        if ($activeAlertDevIds !== []) {
            $downBgpQb->whereNotIn('b.device_id', $activeAlertDevIds);
        }
        $blindBgp = $downBgpQb->limit(10)->get()->map(static fn ($r) => (array) $r)->all();

        $errPortsQb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInErrors'])
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up')
            ->whereRaw('(COALESCE(p.ifInErrors_delta,0) > 0 OR COALESCE(p.ifOutErrors_delta,0) > 0)');
        $this->scopeByDevice($errPortsQb, 'p.device_id');
        if ($activeAlertDevIds !== []) {
            $errPortsQb->whereNotIn('p.device_id', $activeAlertDevIds);
        }
        $blindPorts = $errPortsQb->limit(10)->get()->map(static fn ($r) => (array) $r)->all();

        return [
            'source' => 'native_db',
            'lookback_days' => $days,
            'noisiest_rules' => $noisyRules,
            'noisiest_devices' => $noisyDevices,
            'blind_spots' => [
                'unalerted_down_bgp_peers' => $blindBgp,
                'unalerted_active_error_ports' => $blindPorts,
            ],
        ];
    }

    /**
     * Normalizes a raw log line into a cluster template by masking IPs, MACs,
     * interface indices, hex tokens, and numbers.
     */
    public static function normalizeLogPattern(string $msg): string
    {
        $s = trim($msg);
        $s = (string) preg_replace('/\b([0-9a-fA-F]{2}[:-]){5}[0-9a-fA-F]{2}\b/', '<MAC>', $s);
        $s = (string) preg_replace('/\b\d{1,3}(?:\.\d{1,3}){3}(?:\/\d{1,2})?\b/', '<IP>', $s);
        $s = (string) preg_replace('/\b\d+\/\d+\/\d+[a-zA-Z0-9]*\b/', '<PORT>', $s);
        $s = (string) preg_replace('/\b0x[0-9a-fA-F]+\b/', '<HEX>', $s);
        $s = (string) preg_replace('/\b\d+\b/', '<N>', $s);
        $s = (string) preg_replace('/\s+/', ' ', $s);

        return substr($s, 0, 220);
    }

    /** @return array<string, mixed> */
    private function logPatternCluster(array $args): array
    {
        $hours = max(1, min(168, (int) ($args['hours'] ?? 24)));
        $limit = max(5, min(30, (int) ($args['limit'] ?? 15)));
        $source = strtolower(trim((string) ($args['source'] ?? 'both')));
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : null;
        if ($deviceId !== null) {
            $this->assertDeviceAllowed($deviceId);
        }
        $since = date('Y-m-d H:i:s', time() - ($hours * 3600));

        $clusters = [];
        $totalLines = 0;

        $ingest = static function (string $srcName, string $msg, string $ts, string $host) use (&$clusters, &$totalLines): void {
            $totalLines++;
            $tpl = self::normalizeLogPattern($msg);
            $key = $srcName.'|'.$tpl;
            if (! isset($clusters[$key])) {
                $clusters[$key] = [
                    'source' => $srcName,
                    'template' => $tpl,
                    'count' => 0,
                    'first_seen' => $ts,
                    'last_seen' => $ts,
                    'sample_host' => $host,
                    'sample_message' => substr(trim($msg), 0, 240),
                ];
            }
            $clusters[$key]['count']++;
            if ($ts < $clusters[$key]['first_seen']) {
                $clusters[$key]['first_seen'] = $ts;
            }
            if ($ts > $clusters[$key]['last_seen']) {
                $clusters[$key]['last_seen'] = $ts;
            }
        };

        if ($source === 'both' || $source === 'eventlog') {
            $evQb = DB::table('eventlog as e')
                ->leftJoin('devices as d', 'd.device_id', '=', 'e.device_id')
                ->select(['e.message', 'e.datetime', 'd.hostname'])
                ->where('e.datetime', '>=', $since);
            $this->scopeByDevice($evQb, 'e.device_id');
            if ($deviceId !== null) {
                $evQb->where('e.device_id', $deviceId);
            }
            foreach ($evQb->orderByDesc('e.datetime')->limit(2000)->get() as $r) {
                $ingest('eventlog', (string) ($r->message ?? ''), (string) ($r->datetime ?? ''), (string) ($r->hostname ?? ''));
            }
        }

        if ($source === 'both' || $source === 'syslog') {
            $syQb = DB::table('syslog as s')
                ->leftJoin('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['s.msg', 's.timestamp', 'd.hostname'])
                ->where('s.timestamp', '>=', $since);
            $this->scopeByDevice($syQb, 's.device_id');
            if ($deviceId !== null) {
                $syQb->where('s.device_id', $deviceId);
            }
            foreach ($syQb->orderByDesc('s.timestamp')->limit(3000)->get() as $r) {
                $ingest('syslog', (string) ($r->msg ?? ''), (string) ($r->timestamp ?? ''), (string) ($r->hostname ?? ''));
            }
        }

        $list = array_values($clusters);
        usort($list, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'source' => 'native_db',
            'hours' => $hours,
            'total_lines_scanned' => $totalLines,
            'unique_templates' => count($list),
            'top_patterns' => array_slice($list, 0, $limit),
        ];
    }

    /** @return array<string, mixed> */
    private function blastRadius(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        if ($deviceId <= 0 && ! empty($args['hostname'])) {
            $h = trim((string) $args['hostname']);
            $deviceId = (int) (DB::table('devices')->where('hostname', $h)->orWhere('sysName', $h)->orWhere('display', $h)->value('device_id') ?? 0);
        }
        if ($deviceId <= 0) {
            throw new RuntimeException('blast_radius requires device_id or hostname.');
        }
        $this->assertDeviceAllowed($deviceId);

        $maxHops = max(1, min(3, (int) ($args['hops'] ?? 2)));
        $rootHost = (string) (DB::table('devices')->where('device_id', $deviceId)->value('hostname') ?? ('device_'.$deviceId));

        $visited = [$deviceId => 0];
        $frontier = [$deviceId];
        $edges = [];
        $nodes = [$deviceId => ['device_id' => $deviceId, 'hostname' => $rootHost, 'hop' => 0]];

        for ($hop = 1; $hop <= $maxHops && $frontier !== []; $hop++) {
            $links = DB::table('links as l')
                ->leftJoin('ports as lp', 'lp.port_id', '=', 'l.local_port_id')
                ->select(['l.local_device_id', 'lp.ifName as local_port', 'l.remote_device_id', 'l.remote_hostname', 'l.remote_port', 'l.protocol'])
                ->whereIn('l.local_device_id', $frontier)
                ->where('l.active', 1)
                ->limit(250)
                ->get();

            $nextFrontier = [];
            foreach ($links as $lk) {
                $srcId = (int) $lk->local_device_id;
                $dstId = (int) ($lk->remote_device_id ?? 0);
                $dstHost = trim((string) ($lk->remote_hostname ?? ''));
                if ($dstHost === '' && $dstId > 0) {
                    $dstHost = (string) (DB::table('devices')->where('device_id', $dstId)->value('hostname') ?? ('device_'.$dstId));
                }
                if ($dstHost === '') {
                    continue;
                }
                $edges[] = [
                    'from_device_id' => $srcId,
                    'from_hostname' => $nodes[$srcId]['hostname'] ?? ('device_'.$srcId),
                    'local_port' => (string) ($lk->local_port ?? ''),
                    'to_device_id' => $dstId,
                    'to_hostname' => $dstHost,
                    'remote_port' => (string) ($lk->remote_port ?? ''),
                    'protocol' => (string) ($lk->protocol ?? 'lldp'),
                    'hop' => $hop,
                ];
                if ($dstId > 0 && ! isset($visited[$dstId])) {
                    $visited[$dstId] = $hop;
                    $nodes[$dstId] = ['device_id' => $dstId, 'hostname' => $dstHost, 'hop' => $hop];
                    $nextFrontier[] = $dstId;
                }
            }
            $frontier = array_values(array_unique($nextFrontier));
        }

        $impactedIds = array_keys($visited);
        $activePorts = (int) DB::table('ports')->whereIn('device_id', $impactedIds)->where('deleted', 0)->where('ifOperStatus', 'up')->count();
        $bgpPeers = (int) DB::table('bgpPeers')->whereIn('device_id', $impactedIds)->where('bgpPeerState', 'established')->count();
        $ospfNbrs = (int) DB::table('ospf_nbrs')->whereIn('device_id', $impactedIds)->count();
        $nacClients = Schema::hasTable('ports_nac')
            ? (int) DB::table('ports_nac')->whereIn('device_id', $impactedIds)->where('historical', 0)->count()
            : 0;

        return [
            'source' => 'native_db',
            'root_device' => ['device_id' => $deviceId, 'hostname' => $rootHost],
            'max_hops' => $maxHops,
            'impact_summary' => [
                'total_devices_in_radius' => count($nodes),
                'downstream_neighbors' => max(0, count($nodes) - 1),
                'active_up_ports' => $activePorts,
                'active_nac_clients' => $nacClients,
                'established_bgp_peers' => $bgpPeers,
                'ospf_neighbors' => $ospfNbrs,
            ],
            'nodes' => array_values($nodes),
            'edges' => array_slice($edges, 0, 80),
        ];
    }

    /** @return array<string, mixed> */
    private function fleetSecurityScan(array $args): array
    {
        $limit = max(5, min(50, (int) ($args['limit'] ?? 25)));
        $osFilter = trim((string) ($args['os'] ?? ''));

        // 1. SNMP version breakdown (v1 / v2c vs v3)
        $snmpQb = DB::table('devices')
            ->select(['snmpver', DB::raw('COUNT(*) as device_count')])
            ->where('disabled', 0)
            ->groupBy('snmpver');
        $this->scopeByDevice($snmpQb, 'device_id');
        if ($osFilter !== '') {
            $snmpQb->where('os', 'like', '%'.$osFilter.'%');
        }
        $snmpBreakdown = $snmpQb->get()->map(static fn ($r) => (array) $r)->all();

        $legacySnmpQb = DB::table('devices')
            ->select(['device_id', 'hostname', 'os', 'version', 'snmpver'])
            ->where('disabled', 0)
            ->whereIn('snmpver', ['v1', 'v2c']);
        $this->scopeByDevice($legacySnmpQb, 'device_id');
        if ($osFilter !== '') {
            $legacySnmpQb->where('os', 'like', '%'.$osFilter.'%');
        }
        $legacySnmpDevices = $legacySnmpQb->orderBy('hostname')->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 2. OS & Firmware version inventory (for CVE correlation)
        $verQb = DB::table('devices')
            ->select(['os', 'version', 'hardware', DB::raw('COUNT(*) as count')])
            ->where('disabled', 0)
            ->groupBy('os', 'version', 'hardware')
            ->orderByDesc('count');
        $this->scopeByDevice($verQb, 'device_id');
        if ($osFilter !== '') {
            $verQb->where('os', 'like', '%'.$osFilter.'%');
        }
        $firmwareMatrix = $verQb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        // 3. NAC posture summary
        $nacSummary = [];
        if (Schema::hasTable('ports_nac')) {
            $nacQb = DB::table('ports_nac')
                ->select(['method', 'authc_status', 'authz_status', DB::raw('COUNT(*) as count')])
                ->where('historical', 0)
                ->groupBy('method', 'authc_status', 'authz_status');
            $this->scopeByDevice($nacQb, 'device_id');
            $nacSummary = $nacQb->get()->map(static fn ($r) => (array) $r)->all();
        }

        // 4. Recent 24h auth / DoS / failed login syslog counts
        $since = date('Y-m-d H:i:s', time() - 86400);
        $secLogsQb = DB::table('syslog as s')
            ->leftJoin('devices as d', 'd.device_id', '=', 's.device_id')
            ->select(['s.device_id', 'd.hostname', DB::raw('COUNT(*) as security_events')])
            ->where('s.timestamp', '>=', $since)
            ->where(static function ($w): void {
                $w->where('s.msg', 'like', '%dos%')
                    ->orWhere('s.msg', 'like', '%auth%fail%')
                    ->orWhere('s.msg', 'like', '%invalid%user%')
                    ->orWhere('s.msg', 'like', '%denied%')
                    ->orWhere('s.msg', 'like', '%attack%');
            })
            ->groupBy('s.device_id', 'd.hostname')
            ->orderByDesc('security_events');
        $this->scopeByDevice($secLogsQb, 's.device_id');
        $secLogTalkers = $secLogsQb->limit(15)->get()->map(static fn ($r) => (array) $r)->all();

        return [
            'source' => 'native_db',
            'snmp_version_breakdown' => $snmpBreakdown,
            'legacy_snmp_v1_v2c_sample' => $legacySnmpDevices,
            'firmware_version_matrix' => $firmwareMatrix,
            'active_nac_posture' => $nacSummary,
            'recent_24h_security_syslog_talkers' => $secLogTalkers,
        ];
    }

    /** @return array<string, mixed> */
    private function correlateActiveAlerts(array $args): array
    {
        $windowMin = max(1, min(120, (int) ($args['window_minutes'] ?? 10)));
        $qb = DB::table('alerts as a')
            ->join('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->leftJoin('locations as loc', 'loc.id', '=', 'd.location_id')
            ->select([
                'a.id as alert_id',
                'a.device_id',
                'd.hostname',
                'd.status as device_up',
                'd.os',
                'loc.location',
                'r.name as rule_name',
                'r.severity',
                'a.timestamp',
                'a.state',
            ])
            ->where('a.state', 1)
            ->orderBy('a.timestamp');
        $this->scopeByDevice($qb, 'a.device_id');
        $alerts = $qb->limit(200)->get()->map(static fn ($r) => (array) $r)->all();

        if ($alerts === []) {
            return [
                'source' => 'native_db',
                'active_alert_count' => 0,
                'clusters' => [],
                'message' => 'No active firing alerts to correlate.',
            ];
        }

        $alertDevIds = array_values(array_unique(array_map(static fn (array $a): int => (int) $a['device_id'], $alerts)));
        $links = DB::table('links')
            ->select(['local_device_id', 'remote_device_id'])
            ->where('active', 1)
            ->where(static function ($w) use ($alertDevIds): void {
                $w->whereIn('local_device_id', $alertDevIds)->orWhereIn('remote_device_id', $alertDevIds);
            })
            ->limit(500)
            ->get();

        // Build adjacency & degree counts among alerting devices
        $adj = [];
        foreach ($links as $lk) {
            $u = (int) $lk->local_device_id;
            $v = (int) ($lk->remote_device_id ?? 0);
            if ($u > 0 && $v > 0 && $u !== $v) {
                $adj[$u][$v] = true;
                $adj[$v][$u] = true;
            }
        }

        // Group alerts by location (or "Unassigned") and time bucket
        $clusters = [];
        foreach ($alerts as $al) {
            $loc = trim((string) ($al['location'] ?? '')) ?: 'Unassigned';
            $ts = strtotime((string) ($al['timestamp'] ?? '')) ?: time();
            $bucket = (int) floor($ts / ($windowMin * 60));
            $key = $loc.'|'.$bucket;
            if (! isset($clusters[$key])) {
                $clusters[$key] = [
                    'location' => $loc,
                    'window_start' => gmdate('Y-m-d H:i:s', $bucket * $windowMin * 60).' UTC',
                    'alert_count' => 0,
                    'devices' => [],
                    'alerts' => [],
                ];
            }
            $did = (int) $al['device_id'];
            $clusters[$key]['alert_count']++;
            $clusters[$key]['devices'][$did] = [
                'device_id' => $did,
                'hostname' => (string) $al['hostname'],
                'device_up' => (int) ($al['device_up'] ?? 1),
                'connected_alerting_peers' => count(array_intersect_key($adj[$did] ?? [], array_flip($alertDevIds))),
                'earliest_alert' => min($clusters[$key]['devices'][$did]['earliest_alert'] ?? $al['timestamp'], (string) $al['timestamp']),
            ];
            if (count($clusters[$key]['alerts']) < 25) {
                $clusters[$key]['alerts'][] = [
                    'alert_id' => (int) $al['alert_id'],
                    'hostname' => (string) $al['hostname'],
                    'rule' => (string) ($al['rule_name'] ?? 'Unknown'),
                    'severity' => (string) ($al['severity'] ?? 'critical'),
                    'timestamp' => (string) $al['timestamp'],
                ];
            }
        }

        $outClusters = [];
        foreach ($clusters as $c) {
            $devs = array_values($c['devices']);
            // Rank probable root cause: device down first, then highest connected alerting peers, then earliest timestamp
            usort($devs, static function (array $a, array $b): int {
                if ($a['device_up'] !== $b['device_up']) {
                    return $a['device_up'] <=> $b['device_up'];
                }
                if ($b['connected_alerting_peers'] !== $a['connected_alerting_peers']) {
                    return $b['connected_alerting_peers'] <=> $a['connected_alerting_peers'];
                }

                return strcmp((string) $a['earliest_alert'], (string) $b['earliest_alert']);
            });
            $c['probable_root_cause'] = $devs[0] ?? null;
            $c['affected_device_count'] = count($devs);
            $c['devices'] = array_slice($devs, 0, 15);
            $outClusters[] = $c;
        }

        usort($outClusters, static fn (array $a, array $b): int => $b['alert_count'] <=> $a['alert_count']);

        return [
            'source' => 'native_db',
            'window_minutes' => $windowMin,
            'active_alert_count' => count($alerts),
            'cluster_count' => count($outClusters),
            'clusters' => array_slice($outClusters, 0, 12),
        ];
    }

    /** @return array<string, mixed> */
    private function alertRuleCoverageGap(array $args): array
    {
        $limit = max(5, min(30, (int) ($args['limit'] ?? 15)));
        $rules = DB::table('alert_rules')
            ->select(['id', 'name', 'rule', 'builder', 'severity', 'disabled'])
            ->where('disabled', 0)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        $ruleBlob = strtolower(json_encode($rules) ?: '');
        $hasBgpRule = str_contains($ruleBlob, 'bgppeers') || str_contains($ruleBlob, 'bgp');
        $hasOpticRule = str_contains($ruleBlob, 'dbm') || str_contains($ruleBlob, 'sensor_current') || str_contains($ruleBlob, 'sensors.');
        $hasPortErrRule = str_contains($ruleBlob, 'ifinerrors') || str_contains($ruleBlob, 'ifouterrors');
        $hasStorageRule = str_contains($ruleBlob, 'storage_perc');
        $hasMemRule = str_contains($ruleBlob, 'mempool_perc');

        $bgpCount = (int) DB::table('bgpPeers')->count();
        $opticCount = (int) DB::table('sensors')->where('sensor_class', 'dbm')->count();
        $errPortsQb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['p.port_id', 'd.hostname', 'p.ifName', 'p.ifInErrors_delta', 'p.ifOutErrors_delta'])
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up')
            ->whereRaw('(COALESCE(p.ifInErrors_delta,0) > 0 OR COALESCE(p.ifOutErrors_delta,0) > 0)');
        $this->scopeByDevice($errPortsQb, 'p.device_id');
        $errPorts = $errPortsQb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();

        $recommendations = [];
        if ($bgpCount > 0 && ! $hasBgpRule) {
            $recommendations[] = [
                'gap' => 'BGP Session Down (no enabled BGP alert rule found)',
                'monitored_entities' => $bgpCount,
                'suggested_rule_name' => 'BGP Peer Down',
                'severity' => 'critical',
                'sql_condition' => 'bgpPeers.bgpPeerState != "established" AND bgpPeers.bgpPeerAdminStatus = "start"',
            ];
        }
        if ($opticCount > 0 && ! $hasOpticRule) {
            $recommendations[] = [
                'gap' => 'Optical SFP/QSFP DDM Power Degradation (no enabled sensor/dBm alert rule found)',
                'monitored_entities' => $opticCount,
                'suggested_rule_name' => 'Optical Transceiver RX/TX Power Out of Range',
                'severity' => 'warning',
                'sql_condition' => 'sensors.sensor_class = "dbm" AND (sensors.sensor_current <= sensors.sensor_limit_low OR sensors.sensor_current >= sensors.sensor_limit)',
            ];
        }
        if ($errPorts !== [] && ! $hasPortErrRule) {
            $recommendations[] = [
                'gap' => 'Active Interface CRC / Input-Output Errors (no enabled port error alert rule found)',
                'monitored_entities' => count($errPorts),
                'suggested_rule_name' => 'Port Errors Incrementing',
                'severity' => 'warning',
                'sql_condition' => 'ports.ifOperStatus = "up" AND (ports.ifInErrors_delta > 0 OR ports.ifOutErrors_delta > 0)',
                'sample_ports' => $errPorts,
            ];
        }
        if (! $hasStorageRule) {
            $recommendations[] = [
                'gap' => 'Storage / Disk Utilization (no enabled storage_perc rule found)',
                'suggested_rule_name' => 'Storage Utilization > 85%',
                'severity' => 'warning',
                'sql_condition' => 'storage.storage_perc >= 85',
            ];
        }
        if (! $hasMemRule) {
            $recommendations[] = [
                'gap' => 'Memory Pool Utilization (no enabled mempool_perc rule found)',
                'suggested_rule_name' => 'Memory Pool Utilization > 90%',
                'severity' => 'warning',
                'sql_condition' => 'mempools.mempool_perc >= 90',
            ];
        }

        return [
            'source' => 'native_db',
            'enabled_alert_rules_count' => count($rules),
            'coverage_checks' => [
                'bgp_peers_monitored' => $bgpCount,
                'has_bgp_rule' => $hasBgpRule,
                'optical_dbm_sensors' => $opticCount,
                'has_optical_rule' => $hasOpticRule,
                'active_error_ports_sample' => count($errPorts),
                'has_port_error_rule' => $hasPortErrRule,
                'has_storage_rule' => $hasStorageRule,
                'has_mempool_rule' => $hasMemRule,
            ],
            'recommendations' => $recommendations,
        ];
    }

    /** @return array<string, mixed> */
    private function changeImpactCorrelation(array $args): array
    {
        $hours = max(1, min(168, (int) ($args['hours'] ?? 48)));
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : null;
        if ($deviceId !== null) {
            $this->assertDeviceAllowed($deviceId);
        }
        $since = date('Y-m-d H:i:s', time() - ($hours * 3600));

        // 1. Recent change events in eventlog (reboots, OS/version/hardware changes, config/interface admin changes)
        $evQb = DB::table('eventlog as e')
            ->join('devices as d', 'd.device_id', '=', 'e.device_id')
            ->select(['e.device_id', 'd.hostname', 'e.type', 'e.message', 'e.datetime'])
            ->where('e.datetime', '>=', $since)
            ->where(static function ($w): void {
                $w->where('e.type', 'reboot')
                    ->orWhere('e.message', 'like', '%reboot%')
                    ->orWhere('e.message', 'like', '%OS version%')
                    ->orWhere('e.message', 'like', '%version changed%')
                    ->orWhere('e.message', 'like', '%sysDescr%')
                    ->orWhere('e.message', 'like', '%config%')
                    ->orWhere('e.message', 'like', '%ifAdminStatus%');
            })
            ->orderByDesc('e.datetime');
        $this->scopeByDevice($evQb, 'e.device_id');
        if ($deviceId !== null) {
            $evQb->where('e.device_id', $deviceId);
        }
        $changes = $evQb->limit(60)->get()->map(static fn ($r) => (array) $r)->all();

        $changedDevIds = array_values(array_unique(array_map(static fn (array $c): int => (int) $c['device_id'], $changes)));

        // 2. Subsequent alert_log fires on those changed devices
        $postChangeAlerts = [];
        if ($changedDevIds !== []) {
            $alQb = DB::table('alert_log as al')
                ->join('devices as d', 'd.device_id', '=', 'al.device_id')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'al.rule_id')
                ->select(['al.device_id', 'd.hostname', 'r.name as rule_name', 'al.state', 'al.time_logged'])
                ->whereIn('al.device_id', $changedDevIds)
                ->where('al.state', 1)
                ->where('al.time_logged', '>=', $since)
                ->orderByDesc('al.time_logged');
            $this->scopeByDevice($alQb, 'al.device_id');
            $postChangeAlerts = $alQb->limit(50)->get()->map(static fn ($r) => (array) $r)->all();
        }

        // Group correlations per device
        $byDevice = [];
        foreach ($changes as $ch) {
            $did = (int) $ch['device_id'];
            if (! isset($byDevice[$did])) {
                $byDevice[$did] = [
                    'device_id' => $did,
                    'hostname' => (string) $ch['hostname'],
                    'changes' => [],
                    'subsequent_alerts' => [],
                ];
            }
            if (count($byDevice[$did]['changes']) < 6) {
                $byDevice[$did]['changes'][] = [
                    'datetime' => (string) $ch['datetime'],
                    'type' => (string) $ch['type'],
                    'message' => substr((string) $ch['message'], 0, 200),
                ];
            }
        }
        foreach ($postChangeAlerts as $pa) {
            $did = (int) $pa['device_id'];
            if (isset($byDevice[$did]) && count($byDevice[$did]['subsequent_alerts']) < 8) {
                $byDevice[$did]['subsequent_alerts'][] = [
                    'time_logged' => (string) $pa['time_logged'],
                    'rule_name' => (string) ($pa['rule_name'] ?? 'Unknown'),
                ];
            }
        }

        $correlated = array_values($byDevice);
        usort($correlated, static fn (array $a, array $b): int => count($b['subsequent_alerts']) <=> count($a['subsequent_alerts']));

        return [
            'source' => 'native_db',
            'lookback_hours' => $hours,
            'devices_with_changes' => count($correlated),
            'total_change_events' => count($changes),
            'correlated_devices' => array_slice($correlated, 0, 15),
        ];
    }

    /** @return array<string, mixed> */
    private function oxidizedFleetDrift(array $args): array
    {
        $baseUrl = $this->resolveOxidizedUrl();
        if ($baseUrl === '') {
            throw new RuntimeException('Oxidized URL is not configured in LibreNMS.');
        }

        $limit = max(2, min(20, (int) ($args['limit'] ?? 10)));
        $osFilter = trim((string) ($args['os'] ?? ''));
        $hostFilter = trim((string) ($args['hostname_contains'] ?? ''));
        $reqPat = trim((string) ($args['required_pattern'] ?? ''));
        $forbPat = trim((string) ($args['forbidden_pattern'] ?? ''));

        $qb = DB::table('devices')
            ->select(['device_id', 'hostname', 'sysName', 'os', 'version'])
            ->where('disabled', 0);
        $this->scopeByDevice($qb, 'device_id');
        if ($osFilter !== '') {
            $qb->where('os', 'like', '%'.$osFilter.'%');
        }
        if ($hostFilter !== '') {
            $qb->where('hostname', 'like', '%'.$hostFilter.'%');
        }
        $devices = $qb->orderBy('hostname')->limit($limit)->get();

        $results = [];
        $fetchErrors = [];
        foreach ($devices as $dev) {
            $host = (string) ($dev->hostname ?: $dev->sysName);
            if ($host === '') {
                continue;
            }
            try {
                $cfg = $this->httpGet($baseUrl.'/node/fetch/'.rawurlencode($host));
            } catch (Throwable $e) {
                $fetchErrors[] = ['hostname' => $host, 'error' => $e->getMessage()];
                continue;
            }

            $low = strtolower($cfg);
            $checks = [
                'has_syslog' => (bool) preg_match('/\b(syslog|swlog|logging\s+host|logging\s+\d|info-center\s+loghost)\b/i', $cfg),
                'has_ntp' => (bool) preg_match('/\b(ntp\s+server|sntp|system\s+ntp|clock\s+ntp)\b/i', $cfg),
                'has_snmpv3' => (bool) preg_match('/\b(snmp.*v3|snmp-server\s+user|user\s+.*snmp|snmp\s+security)\b/i', $cfg),
                'has_telnet_or_http' => (bool) preg_match('/\b(ip\s+service\s+telnet|ip\s+http\s+server|service\s+telnet|telnet\s+server\s+enable)\b/i', $cfg) && ! str_contains($low, 'no ip http server'),
                'has_aaa_radius' => (bool) preg_match('/\b(radius|tacacs|aaa\s+authentication)\b/i', $cfg),
            ];
            if ($reqPat !== '') {
                $checks['matches_required_pattern'] = (@preg_match('/'.$reqPat.'/i', $cfg) === 1) || stripos($cfg, $reqPat) !== false;
            }
            if ($forbPat !== '') {
                $checks['violates_forbidden_pattern'] = (@preg_match('/'.$forbPat.'/i', $cfg) === 1) || stripos($cfg, $forbPat) !== false;
            }

            $drifts = [];
            if (! $checks['has_syslog']) {
                $drifts[] = 'missing_remote_syslog';
            }
            if (! $checks['has_ntp']) {
                $drifts[] = 'missing_ntp';
            }
            if (! $checks['has_snmpv3']) {
                $drifts[] = 'no_snmpv3_stanza';
            }
            if ($checks['has_telnet_or_http']) {
                $drifts[] = 'insecure_telnet_or_http';
            }
            if ($reqPat !== '' && empty($checks['matches_required_pattern'])) {
                $drifts[] = 'missing_required_pattern';
            }
            if ($forbPat !== '' && ! empty($checks['violates_forbidden_pattern'])) {
                $drifts[] = 'contains_forbidden_pattern';
            }

            $results[] = [
                'device_id' => (int) $dev->device_id,
                'hostname' => $host,
                'os' => (string) ($dev->os ?? ''),
                'version' => (string) ($dev->version ?? ''),
                'config_lines' => substr_count($cfg, "\n") + 1,
                'checks' => $checks,
                'drift_flags' => $drifts,
            ];
        }

        usort($results, static fn (array $a, array $b): int => count($b['drift_flags']) <=> count($a['drift_flags']));

        return [
            'source' => 'native_oxidized',
            'filters' => [
                'os' => $osFilter,
                'hostname_contains' => $hostFilter,
                'required_pattern' => $reqPat,
                'forbidden_pattern' => $forbPat,
            ],
            'devices_audited' => count($results),
            'devices_with_drift' => count(array_filter($results, static fn (array $r): bool => $r['drift_flags'] !== [])),
            'fetch_errors' => $fetchErrors,
            'audit_matrix' => $results,
        ];
    }

    /** @return array<string, mixed> */
    private function clientLocate(array $args): array
    {
        $raw = trim((string) ($args['query'] ?? ''));
        if ($raw === '') {
            throw new RuntimeException('client_locate requires a query (IP address, MAC address, or 802.1X username).');
        }

        $isIp = filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', $raw) ?? '');
        $isMac = strlen($cleanMac) === 12;

        $resolvedMacs = [];
        $resolvedIps = [];
        if ($isMac) {
            $resolvedMacs[$cleanMac] = true;
        }
        if ($isIp) {
            $resolvedIps[$raw] = true;
        }

        // 1. Check ARP table (ipv4_mac)
        $arpQb = DB::table('ipv4_mac as m')
            ->leftJoin('devices as d', 'd.device_id', '=', 'm.device_id')
            ->leftJoin('ports as p', 'p.port_id', '=', 'm.port_id')
            ->select(['m.ipv4_address', 'm.mac_address', 'm.device_id', 'd.hostname', 'p.ifName']);
        $this->scopeByDevice($arpQb, 'm.device_id');
        if ($isIp) {
            $arpQb->where('m.ipv4_address', $raw);
        } elseif ($isMac) {
            $arpQb->whereRaw('LOWER(REPLACE(REPLACE(REPLACE(m.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
        } else {
            $arpQb->whereRaw('1 = 0');
        }
        $arpRows = $arpQb->limit(20)->get()->map(static fn ($r) => (array) $r)->all();
        foreach ($arpRows as $ar) {
            $mNorm = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) ($ar['mac_address'] ?? '')) ?? '');
            if (strlen($mNorm) === 12) {
                $resolvedMacs[$mNorm] = true;
            }
            if (! empty($ar['ipv4_address'])) {
                $resolvedIps[(string) $ar['ipv4_address']] = true;
            }
        }

        // 2. Check NAC table (ports_nac) by MAC, IP, or username
        $nacRows = [];
        if (Schema::hasTable('ports_nac')) {
            $nacQb = DB::table('ports_nac as n')
                ->leftJoin('devices as d', 'd.device_id', '=', 'n.device_id')
                ->leftJoin('ports as p', 'p.port_id', '=', 'n.port_id')
                ->select([
                    'n.device_id', 'd.hostname', 'n.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus',
                    'n.mac_address', 'n.ip_address', 'n.username', 'n.vlan', 'n.method', 'n.authc_status', 'n.authz_status', 'n.domain',
                ])
                ->where('n.historical', 0);
            $this->scopeByDevice($nacQb, 'n.device_id');
            $macList = array_keys($resolvedMacs);
            $ipList = array_keys($resolvedIps);
            $nacQb->where(static function ($w) use ($raw, $macList, $ipList): void {
                $w->where('n.username', 'like', '%'.$raw.'%');
                if ($ipList !== []) {
                    $w->orWhereIn('n.ip_address', $ipList);
                }
                foreach ($macList as $mc) {
                    $w->orWhereRaw('LOWER(REPLACE(REPLACE(REPLACE(n.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$mc]);
                }
            });
            $nacRows = $nacQb->limit(20)->get()->map(static fn ($r) => (array) $r)->all();
            foreach ($nacRows as $nr) {
                $mNorm = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) ($nr['mac_address'] ?? '')) ?? '');
                if (strlen($mNorm) === 12) {
                    $resolvedMacs[$mNorm] = true;
                }
                if (! empty($nr['ip_address'])) {
                    $resolvedIps[(string) $nr['ip_address']] = true;
                }
            }
        }

        // 3. Check FDB table (ports_fdb) for all resolved MACs and separate edge access ports from LLDP/CDP uplinks
        $accessPorts = [];
        $uplinkPorts = [];
        $macList = array_keys($resolvedMacs);
        if ($macList !== []) {
            $fdbQb = DB::table('ports_fdb as f')
                ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
                ->select([
                    'f.device_id', 'd.hostname', 'f.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus',
                    'p.ifSpeed', 'p.ifInErrors_delta', 'p.ifOutErrors_delta',
                    'f.mac_address', 'v.vlan_vlan as vlan', 'v.vlan_name',
                ]);
            $this->scopeByDevice($fdbQb, 'f.device_id');
            $fdbQb->where(static function ($w) use ($macList): void {
                foreach ($macList as $mc) {
                    $w->orWhereRaw('LOWER(REPLACE(REPLACE(REPLACE(f.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$mc]);
                }
            });
            $fdbRows = $fdbQb->limit(40)->get()->map(static fn ($r) => (array) $r)->all();

            $portIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['port_id'], $fdbRows)));
            $uplinkPortSet = [];
            if ($portIds !== []) {
                $linkPortIds = DB::table('links')
                    ->where('active', 1)
                    ->whereIn('local_port_id', $portIds)
                    ->pluck('local_port_id')
                    ->all();
                foreach ($linkPortIds as $lpid) {
                    $uplinkPortSet[(int) $lpid] = true;
                }
            }

            foreach ($fdbRows as $fr) {
                $pid = (int) $fr['port_id'];
                if (isset($uplinkPortSet[$pid])) {
                    $fr['port_role'] = 'uplink_lldp_cdp';
                    $uplinkPorts[] = $fr;
                } else {
                    $fr['port_role'] = 'probable_edge_access';
                    $accessPorts[] = $fr;
                }
            }
        }

        return [
            'source' => 'native_db',
            'query' => $raw,
            'resolved_ips' => array_keys($resolvedIps),
            'resolved_macs' => array_keys($resolvedMacs),
            'probable_access_ports' => $accessPorts,
            'nac_sessions' => $nacRows,
            'arp_entries' => $arpRows,
            'uplink_transit_ports' => array_slice($uplinkPorts, 0, 10),
        ];
    }
}
