<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Deterministic Enterprise LAN Troubleshooting Engines:
 * - 2.2 Endpoint Connectivity Troubleshooting (`endpoint_diagnose`)
 * - 2.3 Advanced 10-Category Port Diagnostics (`port_deep_diagnose`)
 * - 2.4 Alcatel-Lucent AOS6/AOS8 Virtual Chassis Diagnostics (`aos_vc_diagnose`)
 * - 2.5 VLAN Consistency & OT-Leak Auditing (`vlan_consistency_audit`)
 * - 2.6 Broadcast Storm & Network Loop Initiating-Port Investigator (`storm_loop_investigate`)
 */
final class LanDiagnosticsService
{
    /**
     * @param array<int, int>|null $allowedDeviceIds Null = full access, array = RBAC-scoped device IDs
     */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
    ) {
    }

    /**
     * 2.2 Endpoint Connectivity Troubleshooting: 7-point deterministic health checklist + probable root cause.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function endpointDiagnose(array $args): array
    {
        $query = trim((string) ($args['query'] ?? ''));
        if ($query === '') {
            throw new RuntimeException('endpoint_diagnose requires a query (IP address, MAC address, or 802.1X username).');
        }

        $isIp = filter_var($query, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', $query) ?? '');
        $isMac = strlen($cleanMac) === 12;

        $ip = $isIp ? $query : null;
        $mac = $isMac ? $query : null;

        // 1. ARP lookup
        $arpRows = [];
        if ($isIp || $isMac) {
            $arpQb = DB::table('ipv4_mac as m')
                ->leftJoin('devices as d', 'd.device_id', '=', 'm.device_id')
                ->select(['m.ipv4_address', 'm.mac_address', 'm.device_id', 'd.hostname']);
            $this->scopeByDevice($arpQb, 'm.device_id');
            if ($isIp) {
                $arpQb->where('m.ipv4_address', $query);
            } else {
                $arpQb->whereRaw('LOWER(REPLACE(REPLACE(REPLACE(m.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
            }
            $arpRows = $arpQb->limit(10)->get()->map(static fn ($r) => (array) $r)->all();
            if ($arpRows !== []) {
                $ip = $ip ?: (string) ($arpRows[0]['ipv4_address'] ?? '');
                $mac = $mac ?: (string) ($arpRows[0]['mac_address'] ?? '');
                $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $mac) ?? '');
                $isMac = strlen($cleanMac) === 12;
            }
        }

        // 2. NAC lookup (ports_nac)
        $nacSession = null;
        if (Schema::hasTable('ports_nac')) {
            $nacQb = DB::table('ports_nac as n')
                ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                ->join('ports as p', 'p.port_id', '=', 'n.port_id')
                ->select([
                    'n.device_id', 'd.hostname', 'n.port_id', 'p.ifName', 'p.ifOperStatus', 'p.ifAdminStatus', 'p.ifSpeed', 'p.ifDuplex',
                    'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInDiscards_delta', 'p.ifOutDiscards_delta',
                    'n.mac_address', 'n.ip_address', 'n.username', 'n.vlan', 'n.method', 'n.authc_status', 'n.authz_status', 'n.domain',
                ])
                ->where('n.historical', 0)
                ->where(static function ($w) use ($query, $cleanMac, $isMac, $ip): void {
                    $w->where('n.username', 'like', '%'.$query.'%');
                    if ($ip) {
                        $w->orWhere('n.ip_address', $ip);
                    }
                    if ($isMac) {
                        $w->orWhereRaw('LOWER(REPLACE(REPLACE(REPLACE(n.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
                    }
                });
            $this->scopeByDevice($nacQb, 'n.device_id');
            $row = $nacQb->first();
            if ($row !== null) {
                $nacSession = (array) $row;
                $mac = $mac ?: (string) ($nacSession['mac_address'] ?? '');
                $ip = $ip ?: (string) ($nacSession['ip_address'] ?? '');
                $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $mac) ?? '');
                $isMac = strlen($cleanMac) === 12;
            }
        }

        // 3. FDB lookup (excluding LLDP/CDP uplinks)
        $edgePort = null;
        $macFlapCount = 0;
        if ($isMac) {
            $fdbQb = DB::table('ports_fdb as f')
                ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
                ->select([
                    'f.device_id', 'd.hostname', 'f.port_id', 'p.ifName', 'p.ifAlias', 'p.ifOperStatus', 'p.ifAdminStatus',
                    'p.ifSpeed', 'p.ifDuplex', 'p.ifVlan', 'v.vlan_vlan as vlan',
                    'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInDiscards_delta', 'p.ifOutDiscards_delta',
                ])
                ->whereRaw('LOWER(REPLACE(REPLACE(REPLACE(f.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
            $this->scopeByDevice($fdbQb, 'f.device_id');
            $fdbRows = $fdbQb->limit(25)->get()->map(static fn ($r) => (array) $r)->all();

            $pids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['port_id'], $fdbRows)));
            $uplinks = [];
            if ($pids !== []) {
                foreach (DB::table('links')->where('active', 1)->whereIn('local_port_id', $pids)->pluck('local_port_id') as $lpid) {
                    $uplinks[(int) $lpid] = true;
                }
            }
            $edgeRows = array_values(array_filter($fdbRows, static fn (array $r): bool => ! isset($uplinks[(int) $r['port_id']])));
            $macFlapCount = count($edgeRows);
            $edgePort = $edgeRows[0] ?? ($fdbRows[0] ?? null);
        }

        $portInfo = $edgePort ?? $nacSession;
        $oper = (string) ($portInfo['ifOperStatus'] ?? 'unknown');
        $speedMbps = isset($portInfo['ifSpeed']) && is_numeric($portInfo['ifSpeed']) ? round(((float) $portInfo['ifSpeed']) / 1_000_000, 0) : null;
        $errDelta = (int) ($portInfo['ifInErrors_delta'] ?? 0) + (int) ($portInfo['ifOutErrors_delta'] ?? 0);
        $discDelta = (int) ($portInfo['ifInDiscards_delta'] ?? 0) + (int) ($portInfo['ifOutDiscards_delta'] ?? 0);
        $assignedVlan = $nacSession['vlan'] ?? ($edgePort['vlan'] ?? ($edgePort['ifVlan'] ?? null));

        $verdict = self::buildEndpointVerdict([
            'found' => $portInfo !== null,
            'oper_status' => $oper,
            'mac_learned' => $edgePort !== null,
            'mac_flap_ports' => $macFlapCount,
            'nac_authc' => (string) ($nacSession['authc_status'] ?? ''),
            'nac_authz' => (string) ($nacSession['authz_status'] ?? ''),
            'assigned_vlan' => $assignedVlan,
            'has_ip' => ($ip !== null && $ip !== '') || $arpRows !== [],
            'error_delta' => $errDelta,
            'discard_delta' => $discDelta,
        ]);

        return [
            'source' => 'native_lan_diagnostics',
            'query' => $query,
            'checklist' => [
                'switch_and_port' => $portInfo !== null ? (($portInfo['hostname'] ?? '').' / '.($portInfo['ifName'] ?? '')) : 'Not found',
                'device_id' => $portInfo['device_id'] ?? null,
                'port_id' => $portInfo['port_id'] ?? null,
                'physical_connectivity' => $portInfo !== null ? ($oper.($speedMbps !== null ? " · {$speedMbps} Mbps" : '').(! empty($portInfo['ifDuplex']) ? ' · '.$portInfo['ifDuplex'] : '')) : 'Unknown',
                'mac_address_learned' => $edgePort !== null,
                'mac_address' => $mac,
                'mac_flapping_ports' => $macFlapCount,
                'nac_authentication' => $nacSession !== null ? [
                    'method' => $nacSession['method'] ?? '',
                    'authc_status' => $nacSession['authc_status'] ?? '',
                    'authz_status' => $nacSession['authz_status'] ?? '',
                    'username' => $nacSession['username'] ?? '',
                    'domain' => $nacSession['domain'] ?? '',
                ] : 'No active NAC session',
                'assigned_vlan' => $assignedVlan,
                'ip_arp_present' => ($ip !== null && $ip !== '') || $arpRows !== [],
                'ip_address' => $ip,
                'interface_errors_delta' => $errDelta,
                'interface_discards_delta' => $discDelta,
            ],
            'probable_root_cause' => $verdict['root_cause'],
            'severity' => $verdict['severity'],
            'recommended_next_checks' => $verdict['next_checks'],
        ];
    }

    /**
     * Pure-PHP deterministic endpoint connectivity verdict classifier.
     *
     * @param array<string, mixed> $signals
     * @return array{severity: string, root_cause: string, next_checks: array<int, string>}
     */
    public static function buildEndpointVerdict(array $signals): array
    {
        if (empty($signals['found'])) {
            return [
                'severity' => 'warning',
                'root_cause' => 'Endpoint not found in LibreNMS ARP, FDB, or active NAC tables (device may be offline, behind an unmonitored switch, or aged out).',
                'next_checks' => ['Check Graylog RADIUS logs for recent auth attempts', 'Verify BlueCat DHCP lease history', 'Check Nautobot port assignment'],
            ];
        }
        if (($signals['oper_status'] ?? '') !== 'up') {
            return [
                'severity' => 'critical',
                'root_cause' => 'Physical link is DOWN on the access switchport.',
                'next_checks' => ['Check cabling/patch panel in Nautobot', 'Verify PoE budget if endpoint is a phone/AP', 'Check switchport admin status & err-disable logs'],
            ];
        }
        $authc = strtolower((string) ($signals['nac_authc'] ?? ''));
        $authz = strtolower((string) ($signals['nac_authz'] ?? ''));
        if (str_contains($authc, 'fail') || str_contains($authc, 'reject') || str_contains($authz, 'unauth') || str_contains($authz, 'reject') || str_contains($authz, 'block')) {
            $vlanNote = ! empty($signals['assigned_vlan']) ? " (assigned VLAN {$signals['assigned_vlan']})" : '';

            return [
                'severity' => 'critical',
                'root_cause' => "NAC / 802.1X authentication failure resulted in restricted/fallback access{$vlanNote}.",
                'next_checks' => ['Query Graylog RADIUS/Forescout logs for Access-Reject reason', 'Inspect Oxidized UNP/802.1X port stanza', 'Verify endpoint supplicant certificate or MAB entry'],
            ];
        }
        if ((int) ($signals['mac_flap_ports'] ?? 0) > 1) {
            return [
                'severity' => 'warning',
                'root_cause' => 'MAC address detected on multiple non-uplink access ports (possible L2 loop, roaming AP/VM, or duplicate MAC).',
                'next_checks' => ['Run storm_loop_investigate on affected switches', 'Check STP state and loopback-detection logs'],
            ];
        }
        if (empty($signals['has_ip']) && ! empty($signals['mac_learned'])) {
            return [
                'severity' => 'warning',
                'root_cause' => 'MAC address is learned on the switchport, but no IPv4 ARP/DHCP presence is recorded (possible DHCP relay/helper, scope exhaustion, or VLAN mismatch).',
                'next_checks' => ['Verify BlueCat DHCP scope and IP helper-address on SVI', 'Run lan_path_trace from switch to DHCP server'],
            ];
        }
        if ((int) ($signals['error_delta'] ?? 0) > 0 || (int) ($signals['discard_delta'] ?? 0) > 0) {
            return [
                'severity' => 'warning',
                'root_cause' => sprintf('Active interface errors/discards incrementing (errors_delta=%d, discards_delta=%d) degrading endpoint connectivity.', (int) $signals['error_delta'], (int) $signals['discard_delta']),
                'next_checks' => ['Run port_deep_diagnose and port_graph for error/duplex trends', 'Inspect patch cord, SFP optic, or NIC auto-negotiation'],
            ];
        }

        return [
            'severity' => 'ok',
            'root_cause' => 'L1/L2 access port, MAC learning, and IP presence look healthy in LibreNMS.',
            'next_checks' => ['If application traffic still fails, run lan_path_trace to the destination server or check MTR/Akvorado'],
        ];
    }

    /**
     * 2.3 Advanced 10-Category Port Diagnostics (delta-focused).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function portDeepDiagnose(array $args): array
    {
        $portId = (int) ($args['port_id'] ?? 0);
        $deviceId = (int) ($args['device_id'] ?? 0);
        $ifNameArg = trim((string) ($args['ifname'] ?? ''));

        $pq = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['p.*', 'd.hostname', 'd.os']);
        $this->scopeByDevice($pq, 'p.device_id');

        if ($portId > 0) {
            $pq->where('p.port_id', $portId);
        } elseif ($deviceId > 0 && $ifNameArg !== '') {
            $pq->where('p.device_id', $deviceId)->where(static function ($w) use ($ifNameArg): void {
                $w->where('p.ifName', $ifNameArg)->orWhere('p.ifDescr', $ifNameArg);
            });
        } else {
            throw new RuntimeException('port_deep_diagnose requires port_id, or device_id + ifname.');
        }

        $port = $pq->first();
        if ($port === null) {
            throw new RuntimeException('Port not found or access denied.');
        }

        $pid = (int) $port->port_id;
        $did = (int) $port->device_id;
        $ifName = (string) ($port->ifName ?: $port->ifDescr ?: ('port_'.$pid));
        $speedBps = (float) ($port->ifSpeed ?? 0);
        $inBps = (float) ($port->ifInOctets_rate ?? 0) * 8;
        $outBps = (float) ($port->ifOutOctets_rate ?? 0) * 8;

        // Optics & PoE sensors matching this port
        $optics = DB::table('sensors')
            ->select(['sensor_class', 'sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn', 'sensor_limit'])
            ->where('device_id', $did)
            ->whereIn('sensor_class', ['dbm', 'temperature', 'current', 'voltage', 'power'])
            ->where('sensor_descr', 'like', '%'.$ifName.'%')
            ->limit(10)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        // NAC
        $nac = Schema::hasTable('ports_nac')
            ? DB::table('ports_nac')->where('port_id', $pid)->where('historical', 0)->limit(10)->get()->map(static fn ($r) => (array) $r)->all()
            : [];

        // Layer 2: VLANs, STP, LLDP, FDB
        $vlans = Schema::hasTable('ports_vlans')
            ? DB::table('ports_vlans')->select(['vlan', 'untagged', 'state'])->where('port_id', $pid)->limit(40)->get()->map(static fn ($r) => (array) $r)->all()
            : [];
        $stp = Schema::hasTable('ports_stp')
            ? DB::table('ports_stp')->select(['state', 'enable', 'pathCost', 'forwardTransitions'])->where('port_id', $pid)->first()
            : null;
        $lldp = DB::table('links')
            ->select(['remote_hostname', 'remote_port', 'protocol', 'remote_device_id'])
            ->where('local_port_id', $pid)
            ->where('active', 1)
            ->limit(5)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
        $fdbCount = (int) DB::table('ports_fdb')->where('port_id', $pid)->count();
        $fdbSample = DB::table('ports_fdb')->select(['mac_address'])->where('port_id', $pid)->limit(10)->pluck('mac_address')->all();

        // LACP / LAG members
        $lacp = [];
        if (Schema::hasTable('ports_stack') && ! empty($port->ifIndex)) {
            $lacp = DB::table('ports_stack as ps')
                ->join('ports as mp', static function ($j) use ($did): void {
                    $j->on('mp.ifIndex', '=', 'ps.low_ifIndex')->where('mp.device_id', '=', $did);
                })
                ->select(['mp.port_id', 'mp.ifName', 'mp.ifOperStatus', 'mp.ifAdminStatus', 'mp.ifInErrors_delta'])
                ->where('ps.device_id', $did)
                ->where('ps.high_ifIndex', (int) $port->ifIndex)
                ->where('ps.low_ifIndex', '>', 0)
                ->limit(16)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all();
        }

        // History: recent 7d eventlog flaps/changes for this port
        $since7d = date('Y-m-d H:i:s', time() - 7 * 86400);
        $history = DB::table('eventlog')
            ->select(['datetime', 'type', 'message'])
            ->where('device_id', $did)
            ->where('datetime', '>=', $since7d)
            ->where(static function ($w) use ($pid, $ifName): void {
                $w->where('reference', (string) $pid)->orWhere('message', 'like', '%'.$ifName.'%');
            })
            ->orderByDesc('datetime')
            ->limit(15)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        return [
            'source' => 'native_lan_diagnostics',
            'device' => ['device_id' => $did, 'hostname' => (string) $port->hostname, 'os' => (string) ($port->os ?? '')],
            'interface' => [
                'port_id' => $pid,
                'ifName' => $ifName,
                'ifAlias' => (string) ($port->ifAlias ?? ''),
                'admin_status' => (string) ($port->ifAdminStatus ?? ''),
                'oper_status' => (string) ($port->ifOperStatus ?? ''),
                'speed_mbps' => $speedBps > 0 ? round($speedBps / 1_000_000, 1) : 0,
                'duplex' => (string) ($port->ifDuplex ?? ''),
                'mtu' => (int) ($port->ifMtu ?? 0),
                'access_vlan' => $port->ifVlan ?? null,
            ],
            'traffic' => [
                'in_mbps' => round($inBps / 1_000_000, 2),
                'out_mbps' => round($outBps / 1_000_000, 2),
                'in_util_pct' => $speedBps > 0 ? round(($inBps / $speedBps) * 100, 2) : null,
                'out_util_pct' => $speedBps > 0 ? round(($outBps / $speedBps) * 100, 2) : null,
            ],
            'errors_delta_focus' => [
                'in_errors_delta' => (int) ($port->ifInErrors_delta ?? 0),
                'out_errors_delta' => (int) ($port->ifOutErrors_delta ?? 0),
                'in_discards_delta' => (int) ($port->ifInDiscards_delta ?? 0),
                'out_discards_delta' => (int) ($port->ifOutDiscards_delta ?? 0),
                'cumulative_in_errors' => (int) ($port->ifInErrors ?? 0),
                'cumulative_out_errors' => (int) ($port->ifOutErrors ?? 0),
                'actively_incrementing' => ((int) ($port->ifInErrors_delta ?? 0) + (int) ($port->ifOutErrors_delta ?? 0) + (int) ($port->ifInDiscards_delta ?? 0) + (int) ($port->ifOutDiscards_delta ?? 0)) > 0,
            ],
            'optics_and_poe_sensors' => $optics,
            'nac_sessions' => $nac,
            'layer2' => [
                'vlans' => $vlans,
                'stp' => $stp !== null ? (array) $stp : null,
                'lldp_neighbors' => $lldp,
                'fdb_mac_count' => $fdbCount,
                'fdb_mac_sample' => $fdbSample,
            ],
            'lacp_members' => $lacp,
            'history_7d_events' => $history,
        ];
    }

    /**
     * 2.4 Alcatel-Lucent OmniSwitch AOS6/AOS8 Virtual Chassis Diagnostics.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function aosVcDiagnose(array $args): array
    {
        $deviceId = (int) ($args['device_id'] ?? 0);
        $hostname = trim((string) ($args['hostname'] ?? ''));

        $dq = DB::table('devices')->select(['device_id', 'hostname', 'sysName', 'os', 'version', 'hardware', 'uptime', 'status']);
        $this->scopeByDevice($dq, 'device_id');
        if ($deviceId > 0) {
            $dq->where('device_id', $deviceId);
        } elseif ($hostname !== '') {
            $dq->where(static function ($w) use ($hostname): void {
                $w->where('hostname', $hostname)->orWhere('sysName', $hostname)->orWhere('display', $hostname);
            });
        } else {
            throw new RuntimeException('aos_vc_diagnose requires device_id or hostname.');
        }

        $dev = $dq->first();
        if ($dev === null) {
            throw new RuntimeException('Device not found or access denied.');
        }
        $did = (int) $dev->device_id;
        $findings = [];

        // 1. Virtual Chassis members & firmware consistency via entPhysical
        $chassisMembers = [];
        if (Schema::hasTable('entPhysical')) {
            $chassisMembers = DB::table('entPhysical')
                ->select(['entPhysicalName', 'entPhysicalDescr', 'entPhysicalModelName', 'entPhysicalSerialNum', 'entPhysicalFirmwareRev', 'entPhysicalSoftwareRev'])
                ->where('device_id', $did)
                ->whereIn('entPhysicalClass', ['chassis', 'stack', 'module'])
                ->limit(40)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all();

            $fwSet = array_values(array_unique(array_filter(array_map(
                static fn (array $m): string => trim((string) ($m['entPhysicalSoftwareRev'] ?: $m['entPhysicalFirmwareRev'] ?: '')),
                $chassisMembers
            ))));
            if (count($fwSet) > 1) {
                $findings[] = ['severity' => 'warning', 'check' => 'firmware_consistency', 'detail' => 'Inconsistent firmware/software revisions across VC members: '.implode(', ', $fwSet)];
            }
        }

        // 2. VFL / Stack ports
        $vflPorts = DB::table('ports')
            ->select(['port_id', 'ifName', 'ifAlias', 'ifOperStatus', 'ifAdminStatus', 'ifInErrors_delta', 'ifOutErrors_delta'])
            ->where('device_id', $did)
            ->where('deleted', 0)
            ->where(static function ($w): void {
                $w->where('ifName', 'like', '%vfl%')
                    ->orWhere('ifAlias', 'like', '%vfl%')
                    ->orWhere('ifAlias', 'like', '%vf-link%')
                    ->orWhere('ifAlias', 'like', '%stack%');
            })
            ->limit(20)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();
        foreach ($vflPorts as $vp) {
            if (($vp['ifOperStatus'] ?? 'up') !== 'up') {
                $findings[] = ['severity' => 'critical', 'check' => 'vfl_link', 'detail' => "VFL/Stack port {$vp['ifName']} is {$vp['ifOperStatus']}."];
            } elseif (((int) ($vp['ifInErrors_delta'] ?? 0) + (int) ($vp['ifOutErrors_delta'] ?? 0)) > 0) {
                $findings[] = ['severity' => 'warning', 'check' => 'vfl_errors', 'detail' => "Active errors on VFL/Stack port {$vp['ifName']}."];
            }
        }

        // 3. Hardware sensors: PSU, Fan, Temp, Optical DDM
        $hwAlerts = DB::table('sensors')
            ->select(['sensor_class', 'sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit', 'sensor_alert'])
            ->where('device_id', $did)
            ->where(static function ($w): void {
                $w->whereIn('sensor_class', ['state', 'fanspeed', 'power', 'temperature', 'dbm']);
            })
            ->limit(80)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        $badSensors = [];
        foreach ($hwAlerts as $s) {
            $cur = is_numeric($s['sensor_current']) ? (float) $s['sensor_current'] : null;
            $low = is_numeric($s['sensor_limit_low']) ? (float) $s['sensor_limit_low'] : null;
            $high = is_numeric($s['sensor_limit']) ? (float) $s['sensor_limit'] : null;
            $cls = (string) ($s['sensor_class'] ?? '');
            $isBad = ($cur !== null && (($low !== null && $cur < $low) || ($high !== null && $cur > $high)))
                || ($cls === 'dbm' && $cur !== null && $cur <= -14.0);
            if ($isBad) {
                $badSensors[] = $s;
                $findings[] = ['severity' => 'critical', 'check' => 'hardware_sensor', 'detail' => sprintf('Sensor out of threshold: %s (%s = %s)', $s['sensor_descr'], $cls, (string) $s['sensor_current'])];
            }
        }

        // 4. Recent 7d VC / takeover / split-brain / sync / certified-vs-working logs
        $since7d = date('Y-m-d H:i:s', time() - 7 * 86400);
        $vcEvents = DB::table('eventlog')
            ->select(['datetime', 'type', 'message'])
            ->where('device_id', $did)
            ->where('datetime', '>=', $since7d)
            ->where(static function ($w): void {
                $w->where('message', 'like', '%chassis%')
                    ->orWhere('message', 'like', '%vfl%')
                    ->orWhere('message', 'like', '%takeover%')
                    ->orWhere('message', 'like', '%split%')
                    ->orWhere('message', 'like', '%sync%')
                    ->orWhere('message', 'like', '%certified%')
                    ->orWhere('message', 'like', '%working%')
                    ->orWhere('message', 'like', '%reboot%')
                    ->orWhere('message', 'like', '%power%')
                    ->orWhere('message', 'like', '%fan%');
            })
            ->orderByDesc('datetime')
            ->limit(25)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        // 5. UNP / NAC failures on this switch
        $nacFailed = [];
        if (Schema::hasTable('ports_nac')) {
            $nacFailed = DB::table('ports_nac as n')
                ->leftJoin('ports as p', 'p.port_id', '=', 'n.port_id')
                ->select(['p.ifName', 'n.mac_address', 'n.username', 'n.vlan', 'n.method', 'n.authc_status', 'n.authz_status'])
                ->where('n.device_id', $did)
                ->where('n.historical', 0)
                ->where(static function ($w): void {
                    $w->where('n.authc_status', 'like', '%fail%')
                        ->orWhere('n.authc_status', 'like', '%reject%')
                        ->orWhere('n.authz_status', 'like', '%unauth%')
                        ->orWhere('n.authz_status', 'like', '%block%');
                })
                ->limit(15)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all();
            if ($nacFailed !== []) {
                $findings[] = ['severity' => 'warning', 'check' => 'unp_nac', 'detail' => count($nacFailed).' active failed/restricted UNP/NAC client sessions on switch.'];
            }
        }

        return [
            'source' => 'native_lan_diagnostics',
            'device' => [
                'device_id' => $did,
                'hostname' => (string) $dev->hostname,
                'os' => (string) ($dev->os ?? ''),
                'version' => (string) ($dev->version ?? ''),
                'hardware' => (string) ($dev->hardware ?? ''),
                'logical_status_up' => (int) ($dev->status ?? 1) === 1,
            ],
            'vc_members_inventory' => $chassisMembers,
            'vfl_stack_ports' => $vflPorts,
            'out_of_threshold_sensors' => $badSensors,
            'recent_7d_vc_events' => $vcEvents,
            'failed_unp_nac_sessions' => $nacFailed,
            'findings_count' => count($findings),
            'findings' => $findings,
            'recommended_aos_cli_checks' => [
                'show virtual-chassis topology',
                'show virtual-chassis vf-link',
                'show virtual-chassis consistency',
                'show running-directory',
                'show health all',
                'show chassis',
                'show unp user details',
            ],
        ];
    }

    /**
     * 2.5 VLAN Consistency & OT-Segment Leak Auditing across neighboring switches.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function vlanConsistencyAudit(array $args): array
    {
        if (! Schema::hasTable('ports_vlans')) {
            throw new RuntimeException('LibreNMS ports_vlans table not available.');
        }

        $hostFilter = trim((string) ($args['hostname_contains'] ?? ''));
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : null;
        $otVlans = array_values(array_filter(array_map('intval', (array) ($args['ot_vlans'] ?? []))));
        $otAllowedPattern = trim((string) ($args['allowed_ot_hostname_pattern'] ?? ''));

        $linkQb = DB::table('links as l')
            ->join('devices as da', 'da.device_id', '=', 'l.local_device_id')
            ->join('devices as db', 'db.device_id', '=', 'l.remote_device_id')
            ->join('ports as pa', 'pa.port_id', '=', 'l.local_port_id')
            ->join('ports as pb', 'pb.port_id', '=', 'l.remote_port_id')
            ->select([
                'l.local_device_id', 'da.hostname as host_a', 'l.local_port_id', 'pa.ifName as port_a',
                'l.remote_device_id', 'db.hostname as host_b', 'l.remote_port_id', 'pb.ifName as port_b',
            ])
            ->where('l.active', 1)
            ->where('l.local_device_id', '<', DB::raw('l.remote_device_id'))
            ->whereNotNull('l.local_port_id')
            ->whereNotNull('l.remote_port_id');

        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return ['source' => 'native_lan_diagnostics', 'links_checked' => 0, 'mismatches' => [], 'ot_vlan_leaks' => []];
            }
            $linkQb->whereIn('l.local_device_id', $this->allowedDeviceIds)->whereIn('l.remote_device_id', $this->allowedDeviceIds);
        }
        if ($deviceId !== null) {
            $linkQb->where(static function ($w) use ($deviceId): void {
                $w->where('l.local_device_id', $deviceId)->orWhere('l.remote_device_id', $deviceId);
            });
        } elseif ($hostFilter !== '') {
            $linkQb->where(static function ($w) use ($hostFilter): void {
                $w->where('da.hostname', 'like', '%'.$hostFilter.'%')->orWhere('db.hostname', 'like', '%'.$hostFilter.'%');
            });
        }

        $links = $linkQb->limit(80)->get();
        $portIds = [];
        foreach ($links as $lk) {
            $portIds[] = (int) $lk->local_port_id;
            $portIds[] = (int) $lk->remote_port_id;
        }
        $portIds = array_values(array_unique($portIds));

        $vlansByPort = [];
        if ($portIds !== []) {
            foreach (DB::table('ports_vlans')->select(['port_id', 'vlan', 'untagged'])->whereIn('port_id', $portIds)->get() as $pv) {
                $vlansByPort[(int) $pv->port_id][(int) $pv->vlan] = ! empty($pv->untagged) ? 'untagged' : 'tagged';
            }
        }

        $mismatches = [];
        foreach ($links as $lk) {
            $mapA = $vlansByPort[(int) $lk->local_port_id] ?? [];
            $mapB = $vlansByPort[(int) $lk->remote_port_id] ?? [];
            if ($mapA === [] && $mapB === []) {
                continue;
            }
            $diff = self::diffNeighborPortVlans($mapA, $mapB);
            if ($diff['only_on_a'] !== [] || $diff['only_on_b'] !== [] || $diff['tagging_mismatches'] !== []) {
                $mismatches[] = [
                    'link' => "{$lk->host_a}:{$lk->port_a} <-> {$lk->host_b}:{$lk->port_b}",
                    'only_on_side_a' => $diff['only_on_a'],
                    'only_on_side_b' => $diff['only_on_b'],
                    'native_or_tagging_mismatches' => $diff['tagging_mismatches'],
                ];
            }
        }

        // Optional OT VLAN leak check
        $otLeaks = [];
        if ($otVlans !== []) {
            $otQb = DB::table('ports_vlans as pv')
                ->join('devices as d', 'd.device_id', '=', 'pv.device_id')
                ->join('ports as p', 'p.port_id', '=', 'pv.port_id')
                ->select(['d.device_id', 'd.hostname', 'p.ifName', 'pv.vlan', 'pv.untagged'])
                ->whereIn('pv.vlan', $otVlans);
            $this->scopeByDevice($otQb, 'pv.device_id');
            foreach ($otQb->limit(100)->get() as $row) {
                $h = (string) $row->hostname;
                if ($otAllowedPattern !== '' && (stripos($h, $otAllowedPattern) !== false || @preg_match('/'.$otAllowedPattern.'/i', $h) === 1)) {
                    continue;
                }
                $otLeaks[] = [
                    'hostname' => $h,
                    'port' => (string) $row->ifName,
                    'vlan' => (int) $row->vlan,
                    'mode' => ! empty($row->untagged) ? 'untagged' : 'tagged',
                ];
            }
        }

        return [
            'source' => 'native_lan_diagnostics',
            'links_audited' => count($links),
            'trunk_mismatch_count' => count($mismatches),
            'trunk_mismatches' => array_slice($mismatches, 0, 25),
            'ot_vlan_leak_count' => count($otLeaks),
            'ot_vlan_leaks' => array_slice($otLeaks, 0, 25),
        ];
    }

    /**
     * Pure-PHP deterministic VLAN diff between two neighboring switchports.
     *
     * @param array<int, string> $mapA vlan => 'tagged'|'untagged'
     * @param array<int, string> $mapB vlan => 'tagged'|'untagged'
     * @return array{only_on_a: array<int, int>, only_on_b: array<int, int>, tagging_mismatches: array<int, array{vlan: int, side_a: string, side_b: string}>}
     */
    public static function diffNeighborPortVlans(array $mapA, array $mapB): array
    {
        $onlyA = array_values(array_diff(array_keys($mapA), array_keys($mapB)));
        $onlyB = array_values(array_diff(array_keys($mapB), array_keys($mapA)));
        $tagMis = [];
        foreach (array_intersect(array_keys($mapA), array_keys($mapB)) as $v) {
            if ($mapA[$v] !== $mapB[$v]) {
                $tagMis[] = ['vlan' => (int) $v, 'side_a' => $mapA[$v], 'side_b' => $mapB[$v]];
            }
        }

        return [
            'only_on_a' => $onlyA,
            'only_on_b' => $onlyB,
            'tagging_mismatches' => $tagMis,
        ];
    }

    /**
     * 2.6 Broadcast Storm & Network Loop Probable Initiating-Port Investigator.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function stormLoopInvestigate(array $args): array
    {
        $hours = max(1, min(48, (int) ($args['hours'] ?? 6)));
        $hostFilter = trim((string) ($args['hostname_contains'] ?? ''));
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : null;
        $since = date('Y-m-d H:i:s', time() - $hours * 3600);

        $suspectPorts = [];
        $addScore = static function (int $portId, int $devId, string $host, string $ifName, int $pts, string $signal) use (&$suspectPorts): void {
            if (! isset($suspectPorts[$portId])) {
                $suspectPorts[$portId] = [
                    'port_id' => $portId,
                    'device_id' => $devId,
                    'hostname' => $host,
                    'ifName' => $ifName,
                    'score' => 0,
                    'signals' => [],
                ];
            }
            $suspectPorts[$portId]['score'] += $pts;
            $suspectPorts[$portId]['signals'][] = $signal;
        };

        // 1. High non-unicast (broadcast/multicast) packet rate & high port utilization
        $pQb = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'p.ifSpeed', 'p.ifInOctets_rate', 'p.ifInErrors_delta', 'p.ifInDiscards_delta'])
            ->where('p.deleted', 0)
            ->where('p.ifOperStatus', 'up');
        $this->scopeByDevice($pQb, 'p.device_id');
        if ($deviceId !== null) {
            $pQb->where('p.device_id', $deviceId);
        } elseif ($hostFilter !== '') {
            $pQb->where('d.hostname', 'like', '%'.$hostFilter.'%');
        }
        $pQb->where(static function ($w): void {
            $w->whereRaw('(COALESCE(p.ifInOctets_rate,0) * 8 / NULLIF(p.ifSpeed,0)) >= 0.70')
                ->orWhere('p.ifInErrors_delta', '>', 50)
                ->orWhere('p.ifInDiscards_delta', '>', 50);
        });
        foreach ($pQb->limit(40)->get() as $pr) {
            $util = ((float) ($pr->ifSpeed ?? 0)) > 0 ? round((((float) $pr->ifInOctets_rate * 8) / (float) $pr->ifSpeed) * 100, 1) : 0.0;
            if ($util >= 70.0) {
                $addScore((int) $pr->port_id, (int) $pr->device_id, (string) $pr->hostname, (string) $pr->ifName, 30, "High ingress utilization ({$util}%)");
            }
            if ((int) ($pr->ifInErrors_delta ?? 0) > 50 || (int) ($pr->ifInDiscards_delta ?? 0) > 50) {
                $addScore((int) $pr->port_id, (int) $pr->device_id, (string) $pr->hostname, (string) $pr->ifName, 20, "High error/discard burst (err={$pr->ifInErrors_delta}, disc={$pr->ifInDiscards_delta})");
            }
        }

        // 2. Broadcast / multicast PPS from ports_statistics (if present)
        if (Schema::hasTable('ports_statistics')) {
            $bsQb = DB::table('ports_statistics as ps')
                ->join('ports as p', 'p.port_id', '=', 'ps.port_id')
                ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                ->select(['p.port_id', 'p.device_id', 'd.hostname', 'p.ifName', 'ps.ifInBroadcastPkts_rate', 'ps.ifInMulticastPkts_rate'])
                ->whereRaw('(COALESCE(ps.ifInBroadcastPkts_rate,0) >= 200 OR COALESCE(ps.ifInMulticastPkts_rate,0) >= 500)');
            $this->scopeByDevice($bsQb, 'p.device_id');
            if ($deviceId !== null) {
                $bsQb->where('p.device_id', $deviceId);
            } elseif ($hostFilter !== '') {
                $bsQb->where('d.hostname', 'like', '%'.$hostFilter.'%');
            }
            foreach ($bsQb->limit(30)->get() as $br) {
                $bRate = round((float) ($br->ifInBroadcastPkts_rate ?? 0), 1);
                $mRate = round((float) ($br->ifInMulticastPkts_rate ?? 0), 1);
                $addScore((int) $br->port_id, (int) $br->device_id, (string) $br->hostname, (string) $br->ifName, 45, "Broadcast/Multicast spike (bcast={$bRate} pps, mcast={$mRate} pps)");
            }
        }

        // 3. STP high transitions or blocking/discarding state
        if (Schema::hasTable('ports_stp')) {
            $stpQb = DB::table('ports_stp as s')
                ->join('ports as p', 'p.port_id', '=', 's.port_id')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['s.port_id', 's.device_id', 'd.hostname', 'p.ifName', 's.state', 's.forwardTransitions'])
                ->where(static function ($w): void {
                    $w->where('s.forwardTransitions', '>=', 10)->orWhereIn('s.state', ['blocking', 'discarding']);
                });
            $this->scopeByDevice($stpQb, 's.device_id');
            if ($deviceId !== null) {
                $stpQb->where('s.device_id', $deviceId);
            } elseif ($hostFilter !== '') {
                $stpQb->where('d.hostname', 'like', '%'.$hostFilter.'%');
            }
            foreach ($stpQb->limit(30)->get() as $sr) {
                $addScore((int) $sr->port_id, (int) $sr->device_id, (string) $sr->hostname, (string) $sr->ifName, 25, "STP anomaly (state={$sr->state}, transitions={$sr->forwardTransitions})");
            }
        }

        // 4. High CPU devices (storm symptom)
        $highCpu = [];
        if (Schema::hasTable('processors')) {
            $cpuQb = DB::table('processors as pr')
                ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                ->select(['pr.device_id', 'd.hostname', 'pr.processor_descr', 'pr.processor_usage'])
                ->where('pr.processor_usage', '>=', 75);
            $this->scopeByDevice($cpuQb, 'pr.device_id');
            if ($deviceId !== null) {
                $cpuQb->where('pr.device_id', $deviceId);
            } elseif ($hostFilter !== '') {
                $cpuQb->where('d.hostname', 'like', '%'.$hostFilter.'%');
            }
            $highCpu = $cpuQb->orderByDesc('pr.processor_usage')->limit(15)->get()->map(static fn ($r) => (array) $r)->all();
        }

        // 5. Loopback-detection / MAC-flap / storm syslog & eventlog hits
        $loopLogs = DB::table('syslog as s')
            ->join('devices as d', 'd.device_id', '=', 's.device_id')
            ->select(['s.device_id', 'd.hostname', 's.timestamp', 's.msg'])
            ->where('s.timestamp', '>=', $since)
            ->where(static function ($w): void {
                $w->where('s.msg', 'like', '%loop%')
                    ->orWhere('s.msg', 'like', '%storm%')
                    ->orWhere('s.msg', 'like', '%mac%move%')
                    ->orWhere('s.msg', 'like', '%mac%flap%')
                    ->orWhere('s.msg', 'like', '%bpdu%')
                    ->orWhere('s.msg', 'like', '%err-disable%');
            })
            ->orderByDesc('s.timestamp');
        $this->scopeByDevice($loopLogs, 's.device_id');
        if ($deviceId !== null) {
            $loopLogs->where('s.device_id', $deviceId);
        } elseif ($hostFilter !== '') {
            $loopLogs->where('d.hostname', 'like', '%'.$hostFilter.'%');
        }
        $logHits = $loopLogs->limit(25)->get()->map(static fn ($r) => (array) $r)->all();

        $ranked = array_values($suspectPorts);
        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [
            'source' => 'native_lan_diagnostics',
            'lookback_hours' => $hours,
            'probable_initiating_ports' => array_slice($ranked, 0, 10),
            'high_cpu_devices' => $highCpu,
            'loop_or_storm_syslogs' => $logHits,
        ];
    }

    /**
     * 6.4: Dedicated 10-Step NAC Troubleshooting Workflow (Forescout + OmniSwitch MAC Auth / 802.1X / UNP).
     *
     * Executes a deterministic 10-step checklist over collected endpoint evidence and produces
     * a structured root cause + concrete remediation recommendation.
     *
     * @param array<string, mixed> $evidence Keys: mac, ip, hostname, ifName, admin_status, oper_status,
     *   assigned_vlan, expected_vlan, unp_profile, auth_method, authc_status, authz_status,
     *   radius_reachable, forescout_profile, graylog_auth_errors, baseline_drift
     * @return array{steps: array<int, array{step: int, check: string, status: string, detail: string}>, root_cause: string, remediation: string, verdict: string}
     */
    public static function runTenStepNacWorkflow(array $evidence): array
    {
        $mac = (string) ($evidence['mac'] ?? '');
        $ip = (string) ($evidence['ip'] ?? '');
        $host = (string) ($evidence['hostname'] ?? '');
        $port = (string) ($evidence['ifName'] ?? '');
        $admin = strtolower((string) ($evidence['admin_status'] ?? 'up'));
        $oper = strtolower((string) ($evidence['oper_status'] ?? 'up'));
        $assignedVlan = $evidence['assigned_vlan'] ?? null;
        $expectedVlan = $evidence['expected_vlan'] ?? null;
        $unp = (string) ($evidence['unp_profile'] ?? '');
        $authc = strtolower((string) ($evidence['authc_status'] ?? ''));
        $authz = strtolower((string) ($evidence['authz_status'] ?? ''));
        $radiusOk = array_key_exists('radius_reachable', $evidence) ? (bool) $evidence['radius_reachable'] : true;
        $forescout = (string) ($evidence['forescout_profile'] ?? '');
        $graylogErrs = (array) ($evidence['graylog_auth_errors'] ?? []);
        $drift = (string) ($evidence['baseline_drift'] ?? '');

        $steps = [
            ['step' => 1, 'check' => 'locate_mac_arp', 'status' => ($mac !== '' || $ip !== '') ? 'ok' : 'fail', 'detail' => "MAC={$mac}, IP={$ip}"],
            ['step' => 2, 'check' => 'identify_switch_port', 'status' => ($host !== '' && $port !== '') ? 'ok' : 'fail', 'detail' => "{$host}:{$port}"],
            ['step' => 3, 'check' => 'admin_oper_status', 'status' => ($admin === 'up' && $oper === 'up') ? 'ok' : 'fail', 'detail' => "admin={$admin}, oper={$oper}"],
            ['step' => 4, 'check' => 'vlan_and_unp', 'status' => ($expectedVlan !== null && $assignedVlan !== null && (int) $assignedVlan !== (int) $expectedVlan) ? 'fail' : 'ok', 'detail' => 'assigned_vlan='.($assignedVlan ?? 'none').($unp !== '' ? " (UNP: {$unp})" : '')],
            ['step' => 5, 'check' => 'mac_auth_8021x_session', 'status' => (str_contains($authc, 'fail') || str_contains($authz, 'fail') || str_contains($authz, 'reject')) ? 'fail' : 'ok', 'detail' => "authc={$authc}, authz={$authz}"],
            ['step' => 6, 'check' => 'radius_reachability', 'status' => $radiusOk ? 'ok' : 'fail', 'detail' => $radiusOk ? 'RADIUS reachable' : 'RADIUS server unreachable / timeout'],
            ['step' => 7, 'check' => 'forescout_endpoint_profile', 'status' => ($forescout !== '' && preg_match('/quarantine|block|unmanaged|non-?compliant/i', $forescout) === 1) ? 'fail' : ($forescout !== '' ? 'ok' : 'unknown'), 'detail' => $forescout !== '' ? $forescout : 'Forescout integration not attached'],
            ['step' => 8, 'check' => 'graylog_auth_messages', 'status' => $graylogErrs === [] ? 'ok' : 'warning', 'detail' => $graylogErrs === [] ? 'No RADIUS/NAC auth errors in Graylog' : count($graylogErrs).' auth error message(s) observed'],
            ['step' => 9, 'check' => 'baseline_config_comparison', 'status' => $drift === '' ? 'ok' : 'warning', 'detail' => $drift === '' ? 'Port matches NAC/UNP golden baseline' : $drift],
        ];

        $rootCause = 'Endpoint NAC session, port state, VLAN/UNP assignment, and RADIUS path appear healthy.';
        $remediation = 'Verify end-host OS firewall/DHCP client if connectivity issue persists.';
        $verdict = 'healthy';

        if (! $radiusOk) {
            $verdict = 'critical';
            $rootCause = 'RADIUS server unreachable from switch; 802.1X/MAC authentication cannot complete.';
            $remediation = 'Check switch management routing, RADIUS shared secret, and UDP 1812/1813 reachability to RADIUS/Forescout.';
        } elseif ($admin !== 'up' || $oper !== 'up') {
            $verdict = 'critical';
            $rootCause = "Access port {$host}:{$port} is {$oper} (admin: {$admin}).";
            $remediation = $admin !== 'up' ? 'Administratively enable the port after verifying change authorization.' : 'Check patch cable, wall jack, PoE budget, and endpoint NIC.';
        } elseif (str_contains($authc, 'fail') || str_contains($authz, 'fail') || str_contains($authz, 'reject')) {
            $verdict = 'critical';
            $rootCause = "NAC authentication/authorization failed ({$authc}/{$authz}) on {$host}:{$port}.";
            $remediation = 'Inspect Forescout policy & Graylog RADIUS Reject reason; verify MAC whitelist or 802.1X certificate/supplicant.';
        } elseif ($expectedVlan !== null && $assignedVlan !== null && (int) $assignedVlan !== (int) $expectedVlan) {
            $verdict = 'warning';
            $rootCause = "NAC policy / UNP mismatch: endpoint assigned VLAN {$assignedVlan} instead of expected VLAN {$expectedVlan}".($unp !== '' ? " (UNP: {$unp})" : '').'.';
            $remediation = 'Correct the Forescout / RADIUS Filter-Id / Tunnel-Private-Group-ID or OmniSwitch UNP classification rule and re-authenticate the port.';
        } elseif ($forescout !== '' && preg_match('/quarantine|block|non-?compliant/i', $forescout) === 1) {
            $verdict = 'warning';
            $rootCause = "Endpoint placed in restricted Forescout profile ({$forescout}).";
            $remediation = 'Remediate endpoint compliance in Forescout and trigger CoA re-authentication.';
        }

        $steps[] = ['step' => 10, 'check' => 'root_cause_and_remediation', 'status' => $verdict, 'detail' => $rootCause.' | Remediation: '.$remediation];

        return [
            'steps' => $steps,
            'root_cause' => $rootCause,
            'remediation' => $remediation,
            'verdict' => $verdict,
        ];
    }

    /** @param mixed $qb */
    private function scopeByDevice($qb, string $column = 'device_id'): void
    {
        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                $qb->whereRaw('1 = 0');
            } else {
                $qb->whereIn($column, $this->allowedDeviceIds);
            }
        }
    }
}
