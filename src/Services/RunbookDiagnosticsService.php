<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deterministic Runbook Diagnostics Engines (v2.20.0).
 *
 * Backs the dedicated NOC slash runbooks with pure-PHP deterministic database engines
 * (not just prompt templates):
 *   - `/site-health`  -> `site_health_audit`      (complete site LAN health scorecard)
 *   - `/stp-audit`    -> `stp_topology_audit`     (STP root bridges, topology changes, blocked ports)
 *   - `/lacp-audit`   -> `lacp_consistency_audit` (degraded LAGs, speed mismatches, down members)
 *   - `/mac-flapping` -> `mac_flapping_audit`     (multi-port MAC movement & flap syslog correlation)
 *   - `/poe-audit`    -> `poe_fleet_audit`        (PoE consumption, budget headroom & PoE fault states)
 */
final class RunbookDiagnosticsService
{
    /** @param array<int, int>|null $allowedDeviceIds */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
    ) {
    }

    /**
     * Complete Site LAN Health Report (`/site-health`).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function siteHealthAudit(array $args): array
    {
        $devices = $this->resolveDevices($args, 200);
        if ($devices === []) {
            return ['source' => 'native_db', 'devices_scanned' => 0, 'note' => 'No matching devices found in scope.'];
        }
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);

        $downDevices = [];
        foreach ($devices as $d) {
            if ((int) ($d['status'] ?? 1) === 0) {
                $downDevices[] = ['device_id' => (int) $d['device_id'], 'hostname' => (string) $d['hostname'], 'status_reason' => (string) ($d['status_reason'] ?? '')];
            }
        }

        $activeAlerts = EnterpriseDbGuard::hasTable('alerts')
            ? DB::table('alerts')->whereIn('device_id', $devIds)->where('state', 1)->count()
            : 0;

        $errorPorts = DB::table('ports as p')
            ->join('devices as d', 'd.device_id', '=', 'p.device_id')
            ->select(['d.hostname', 'p.device_id', 'p.port_id', 'p.ifName', 'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'p.ifInDiscards_delta'])
            ->whereIn('p.device_id', $devIds)
            ->where('p.deleted', 0)
            ->where(static function ($w): void {
                $w->where('p.ifInErrors_delta', '>', 0)->orWhere('p.ifOutErrors_delta', '>', 0);
            })
            ->orderByDesc('p.ifInErrors_delta')
            ->limit(20)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        $lowOptics = EnterpriseDbGuard::hasTable('sensors')
            ? DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['d.hostname', 's.device_id', 's.sensor_descr', 's.sensor_current', 's.sensor_limit_low_warn'])
                ->whereIn('s.device_id', $devIds)
                ->where('s.sensor_class', 'dbm')
                ->whereNotNull('s.sensor_limit_low_warn')
                ->whereRaw('s.sensor_current <= (s.sensor_limit_low_warn + 2.0)')
                ->where('s.sensor_current', '>', -40.0)
                ->limit(15)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all()
            : [];

        $highCpu = EnterpriseDbGuard::hasTable('processors')
            ? DB::table('processors as pr')
                ->join('devices as d', 'd.device_id', '=', 'pr.device_id')
                ->select(['d.hostname', 'pr.device_id', 'pr.processor_usage'])
                ->whereIn('pr.device_id', $devIds)
                ->where('pr.processor_usage', '>=', 80)
                ->orderByDesc('pr.processor_usage')
                ->limit(10)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all()
            : [];

        $healthScore = self::computeSiteHealthScore(count($devices), count($downDevices), $activeAlerts, count($errorPorts), count($lowOptics), count($highCpu));

        return [
            'source' => 'native_db',
            'site_filter' => (string) ($args['hostname_contains'] ?? ($args['location'] ?? 'scoped_fleet')),
            'health_status' => $healthScore['status'],
            'health_score' => $healthScore['score'],
            'devices_scanned' => count($devices),
            'devices_down_count' => count($downDevices),
            'active_alerts_count' => $activeAlerts,
            'ports_with_error_deltas_count' => count($errorPorts),
            'low_margin_optics_count' => count($lowOptics),
            'high_cpu_devices_count' => count($highCpu),
            'down_devices' => array_slice($downDevices, 0, 20),
            'top_error_ports' => $errorPorts,
            'low_margin_optics' => $lowOptics,
            'high_cpu_devices' => $highCpu,
        ];
    }

    /**
     * STP Topology & Unexpected Root Bridge Auditor (`/stp-audit`).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function stpTopologyAudit(array $args): array
    {
        $devices = $this->resolveDevices($args, 250);
        if ($devices === []) {
            return ['source' => 'native_db', 'devices_scanned' => 0, 'note' => 'No matching devices found in scope.'];
        }
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);
        $devMap = [];
        foreach ($devices as $d) {
            $devMap[(int) $d['device_id']] = (string) $d['hostname'];
        }

        $rootBridges = [];
        $highTopChanges = [];
        if (EnterpriseDbGuard::hasTable('stp')) {
            $stpRows = DB::table('stp')
                ->select(['device_id', 'rootBridge', 'bridgeAddress', 'designatedRoot', 'rootCost', 'topChanges', 'timeSinceTopologyChange'])
                ->whereIn('device_id', $devIds)
                ->limit(500)
                ->get();

            foreach ($stpRows as $r) {
                $dId = (int) $r->device_id;
                $host = $devMap[$dId] ?? ('device#'.$dId);
                $isRoot = ((int) ($r->rootBridge ?? 0) === 1) || ((int) ($r->rootCost ?? -1) === 0);
                if ($isRoot) {
                    $rootBridges[] = [
                        'device_id' => $dId,
                        'hostname' => $host,
                        'bridge_address' => (string) ($r->bridgeAddress ?? ''),
                        'designated_root' => (string) ($r->designatedRoot ?? ''),
                    ];
                }
                if ((int) ($r->topChanges ?? 0) >= 50) {
                    $highTopChanges[] = [
                        'device_id' => $dId,
                        'hostname' => $host,
                        'topology_changes' => (int) $r->topChanges,
                        'seconds_since_last_change' => (int) ($r->timeSinceTopologyChange ?? 0),
                    ];
                }
            }
        }

        $nonForwardingPorts = [];
        if (EnterpriseDbGuard::hasTable('ports_stp')) {
            $pRows = DB::table('ports_stp as ps')
                ->join('ports as p', 'p.port_id', '=', 'ps.port_id')
                ->select(['ps.device_id', 'ps.port_id', 'p.ifName', 'ps.state', 'ps.forwardTransitions'])
                ->whereIn('ps.device_id', $devIds)
                ->whereNotIn('ps.state', ['forwarding', 'disabled'])
                ->limit(50)
                ->get();
            foreach ($pRows as $pr) {
                $nonForwardingPorts[] = [
                    'device_id' => (int) $pr->device_id,
                    'hostname' => $devMap[(int) $pr->device_id] ?? ('device#'.(int) $pr->device_id),
                    'ifName' => (string) ($pr->ifName ?? ''),
                    'stp_state' => (string) ($pr->state ?? ''),
                    'forward_transitions' => (int) ($pr->forwardTransitions ?? 0),
                ];
            }
        }

        $findings = self::evaluateStpFindings($rootBridges, $highTopChanges, $nonForwardingPorts);

        return [
            'source' => 'native_db',
            'devices_scanned' => count($devices),
            'root_bridges_count' => count($rootBridges),
            'root_bridges' => $rootBridges,
            'high_topology_change_switches' => array_slice($highTopChanges, 0, 20),
            'blocked_or_discarding_ports' => $nonForwardingPorts,
            'findings' => $findings,
        ];
    }

    /**
     * LACP / Link Aggregation Consistency Auditor (`/lacp-audit`).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function lacpConsistencyAudit(array $args): array
    {
        $devices = $this->resolveDevices($args, 250);
        if ($devices === []) {
            return ['source' => 'native_db', 'devices_scanned' => 0, 'note' => 'No matching devices found in scope.'];
        }
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);
        $devMap = [];
        foreach ($devices as $d) {
            $devMap[(int) $d['device_id']] = (string) $d['hostname'];
        }

        if (! EnterpriseDbGuard::hasTable('ports_stack')) {
            return ['source' => 'native_db', 'devices_scanned' => count($devices), 'inconsistencies' => [], 'note' => 'ports_stack table unavailable.'];
        }

        $ports = DB::table('ports')
            ->select(['port_id', 'device_id', 'ifIndex', 'ifName', 'ifOperStatus', 'ifAdminStatus', 'ifSpeed', 'ifInErrors_delta'])
            ->whereIn('device_id', $devIds)
            ->where('deleted', 0)
            ->get();
        $portByIdx = [];
        foreach ($ports as $p) {
            $portByIdx[(int) $p->device_id][(int) $p->ifIndex] = (array) $p;
        }

        $stackRows = DB::table('ports_stack')
            ->select(['device_id', 'port_id_high', 'port_id_low'])
            ->whereIn('device_id', $devIds)
            ->where('port_id_high', '>', 0)
            ->where('port_id_low', '>', 0)
            ->limit(3000)
            ->get();

        $lags = [];
        foreach ($stackRows as $st) {
            $dId = (int) $st->device_id;
            $high = $portByIdx[$dId][(int) $st->port_id_high] ?? null;
            $low = $portByIdx[$dId][(int) $st->port_id_low] ?? null;
            if ($high === null || $low === null) {
                continue;
            }
            $lagKey = $dId.'|'.($high['ifName'] ?? ('if#'.$st->port_id_high));
            if (! isset($lags[$lagKey])) {
                $lags[$lagKey] = [
                    'device_id' => $dId,
                    'hostname' => $devMap[$dId] ?? ('device#'.$dId),
                    'lag_name' => (string) ($high['ifName'] ?? ''),
                    'lag_oper_status' => (string) ($high['ifOperStatus'] ?? ''),
                    'members' => [],
                ];
            }
            $lags[$lagKey]['members'][] = [
                'ifName' => (string) ($low['ifName'] ?? ''),
                'oper_status' => (string) ($low['ifOperStatus'] ?? ''),
                'speed' => (int) ($low['ifSpeed'] ?? 0),
                'error_delta' => (int) ($low['ifInErrors_delta'] ?? 0),
            ];
        }

        $issues = self::evaluateLacpBundles(array_values($lags));

        return [
            'source' => 'native_db',
            'devices_scanned' => count($devices),
            'lags_scanned' => count($lags),
            'inconsistent_lags_count' => count($issues),
            'inconsistencies' => array_slice($issues, 0, 30),
        ];
    }

    /**
     * MAC Address Movement / Flapping Auditor (`/mac-flapping`).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function macFlappingAudit(array $args): array
    {
        $devices = $this->resolveDevices($args, 250);
        if ($devices === []) {
            return ['source' => 'native_db', 'devices_scanned' => 0, 'note' => 'No matching devices found in scope.'];
        }
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);
        $hours = EnterpriseDbGuard::clampLogHours((int) ($args['hours'] ?? 6), 48);

        $multiPortMacs = [];
        if (EnterpriseDbGuard::hasTable('ports_fdb')) {
            $rows = DB::table('ports_fdb as f')
                ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                ->select(['f.mac_address', 'f.device_id', 'd.hostname', 'p.ifName', 'f.vlan_id'])
                ->whereIn('f.device_id', $devIds)
                ->limit(15000)
                ->get();

            $byMacPerDev = [];
            foreach ($rows as $r) {
                $mac = strtolower(trim((string) ($r->mac_address ?? '')));
                if ($mac === '') {
                    continue;
                }
                $k = ((int) $r->device_id).'|'.$mac;
                $byMacPerDev[$k]['hostname'] = (string) $r->hostname;
                $byMacPerDev[$k]['device_id'] = (int) $r->device_id;
                $byMacPerDev[$k]['mac'] = $mac;
                $byMacPerDev[$k]['ports'][(string) $r->ifName] = true;
            }
            foreach ($byMacPerDev as $entry) {
                if (count($entry['ports']) >= 2) {
                    $multiPortMacs[] = [
                        'device_id' => $entry['device_id'],
                        'hostname' => $entry['hostname'],
                        'mac' => $entry['mac'],
                        'port_count' => count($entry['ports']),
                        'ports' => array_keys($entry['ports']),
                    ];
                }
            }
            usort($multiPortMacs, static fn (array $a, array $b): int => $b['port_count'] <=> $a['port_count']);
        }

        $flapLogs = [];
        if (EnterpriseDbGuard::hasTable('syslog')) {
            $since = gmdate('Y-m-d H:i:s', time() - ($hours * 3600));
            $flapLogs = DB::table('syslog as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['d.hostname', 's.device_id', 's.timestamp', 's.msg'])
                ->whereIn('s.device_id', $devIds)
                ->where('s.timestamp', '>=', $since)
                ->where(static function ($w): void {
                    $w->where('s.msg', 'like', '%flap%')
                        ->orWhere('s.msg', 'like', '%MAC_MOVE%')
                        ->orWhere('s.msg', 'like', '%relearn%')
                        ->orWhere('s.msg', 'like', '%duplicate mac%');
                })
                ->orderByDesc('s.timestamp')
                ->limit(30)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all();
        }

        return [
            'source' => 'native_db',
            'lookback_hours' => $hours,
            'devices_scanned' => count($devices),
            'multi_port_macs_count' => count($multiPortMacs),
            'syslog_flap_events_count' => count($flapLogs),
            'flapping_macs' => array_slice($multiPortMacs, 0, 25),
            'syslog_flap_events' => $flapLogs,
        ];
    }

    /**
     * PoE Consumption, Budget & Failure Auditor (`/poe-audit`).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function poeFleetAudit(array $args): array
    {
        $devices = $this->resolveDevices($args, 250);
        if ($devices === []) {
            return ['source' => 'native_db', 'devices_scanned' => 0, 'note' => 'No matching devices found in scope.'];
        }
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);

        $highBudget = [];
        if (EnterpriseDbGuard::hasTable('sensors')) {
            $rows = DB::table('sensors as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['d.hostname', 's.device_id', 's.sensor_descr', 's.sensor_current', 's.sensor_limit', 's.sensor_limit_warn'])
                ->whereIn('s.device_id', $devIds)
                ->where('s.sensor_class', 'power')
                ->where('s.sensor_descr', 'like', '%poe%')
                ->limit(300)
                ->get();

            foreach ($rows as $r) {
                $curr = (float) ($r->sensor_current ?? 0);
                $limit = is_numeric($r->sensor_limit) && (float) $r->sensor_limit > 0 ? (float) $r->sensor_limit : null;
                $pct = $limit !== null ? round(($curr / $limit) * 100.0, 1) : null;
                if (($pct !== null && $pct >= 75.0) || ($r->sensor_limit_warn !== null && $curr >= (float) $r->sensor_limit_warn)) {
                    $highBudget[] = [
                        'device_id' => (int) $r->device_id,
                        'hostname' => (string) $r->hostname,
                        'sensor_descr' => (string) $r->sensor_descr,
                        'watts_used' => round($curr, 1),
                        'watts_limit' => $limit,
                        'utilization_pct' => $pct,
                    ];
                }
            }
            usort($highBudget, static fn (array $a, array $b): int => ($b['utilization_pct'] ?? 0) <=> ($a['utilization_pct'] ?? 0));
        }

        $poeFaults = [];
        if (EnterpriseDbGuard::hasTable('syslog')) {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
            $poeFaults = DB::table('syslog as s')
                ->join('devices as d', 'd.device_id', '=', 's.device_id')
                ->select(['d.hostname', 's.device_id', 's.timestamp', 's.msg'])
                ->whereIn('s.device_id', $devIds)
                ->where('s.timestamp', '>=', $since)
                ->where(static function ($w): void {
                    $w->where('s.msg', 'like', '%poe%fault%')
                        ->orWhere('s.msg', 'like', '%poe%overload%')
                        ->orWhere('s.msg', 'like', '%poe%denied%')
                        ->orWhere('s.msg', 'like', '%ILPOWER%');
                })
                ->orderByDesc('s.timestamp')
                ->limit(25)
                ->get()
                ->map(static fn ($r) => (array) $r)
                ->all();
        }

        return [
            'source' => 'native_db',
            'devices_scanned' => count($devices),
            'high_poe_budget_count' => count($highBudget),
            'poe_fault_events_24h' => count($poeFaults),
            'high_poe_budget_switches' => array_slice($highBudget, 0, 20),
            'poe_fault_events' => $poeFaults,
        ];
    }

    /**
     * Pure-PHP deterministic site health score calculator (unit-testable).
     *
     * @return array{score: int, status: string}
     */
    public static function computeSiteHealthScore(int $totalDevices, int $downDevices, int $activeAlerts, int $errorPorts, int $lowOptics, int $highCpu): array
    {
        $score = 100;
        $score -= min(50, $downDevices * 15);
        $score -= min(20, $activeAlerts * 2);
        $score -= min(15, $errorPorts * 3);
        $score -= min(10, $lowOptics * 3);
        $score -= min(10, $highCpu * 5);
        $score = max(0, $score);

        $status = ($downDevices > 0 || $score < 60) ? 'CRITICAL' : ($score < 85 ? 'DEGRADED' : 'HEALTHY');

        return ['score' => $score, 'status' => $status];
    }

    /**
     * Pure-PHP deterministic STP findings evaluator (unit-testable).
     *
     * @param array<int, array<string, mixed>> $rootBridges
     * @param array<int, array<string, mixed>> $highTopChanges
     * @param array<int, array<string, mixed>> $blockedPorts
     * @return array<int, string>
     */
    public static function evaluateStpFindings(array $rootBridges, array $highTopChanges, array $blockedPorts): array
    {
        $findings = [];
        if (count($rootBridges) > 1) {
            $findings[] = 'Multiple STP root bridges detected ('.count($rootBridges).'): verify split STP domains or rogue access-switch root bridge.';
        }
        foreach ($rootBridges as $rb) {
            $h = strtolower((string) ($rb['hostname'] ?? ''));
            if (preg_match('/\b(acc|access|edge|floor)\b/', $h) === 1) {
                $findings[] = "Unexpected STP root bridge on access-tier switch '{$rb['hostname']}' — lower bridge priority on core/distribution switch.";
            }
        }
        if ($highTopChanges !== []) {
            $findings[] = count($highTopChanges).' switch(es) show high STP topology-change counts (potential flapping edge port missing PortFast/EdgePort).';
        }
        if ($blockedPorts !== []) {
            $findings[] = count($blockedPorts).' port(s) currently in non-forwarding STP state (blocking/discarding/broken).';
        }

        return $findings;
    }

    /**
     * Pure-PHP deterministic LACP bundle consistency evaluator (unit-testable).
     *
     * @param array<int, array<string, mixed>> $lags
     * @return array<int, array<string, mixed>>
     */
    public static function evaluateLacpBundles(array $lags): array
    {
        $issues = [];
        foreach ($lags as $lag) {
            $members = (array) ($lag['members'] ?? []);
            $downMembers = [];
            $speeds = [];
            $errorMembers = [];
            foreach ($members as $m) {
                if (strtolower((string) ($m['oper_status'] ?? '')) !== 'up') {
                    $downMembers[] = (string) ($m['ifName'] ?? '');
                } else {
                    if ((int) ($m['speed'] ?? 0) > 0) {
                        $speeds[(int) $m['speed']] = true;
                    }
                }
                if ((int) ($m['error_delta'] ?? 0) > 0) {
                    $errorMembers[] = (string) ($m['ifName'] ?? '');
                }
            }

            $problems = [];
            if ($downMembers !== []) {
                $problems[] = 'Down LAG member(s): '.implode(', ', $downMembers);
            }
            if (count($speeds) > 1) {
                $problems[] = 'Speed mismatch across active LAG members';
            }
            if ($errorMembers !== []) {
                $problems[] = 'Error delta on member(s): '.implode(', ', $errorMembers);
            }

            if ($problems !== []) {
                $issues[] = [
                    'device_id' => $lag['device_id'] ?? 0,
                    'hostname' => $lag['hostname'] ?? '',
                    'lag_name' => $lag['lag_name'] ?? '',
                    'member_count' => count($members),
                    'problems' => $problems,
                ];
            }
        }

        return $issues;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, array<string, mixed>>
     */
    private function resolveDevices(array $args, int $limit = 200): array
    {
        $qb = DB::table('devices')
            ->select(['device_id', 'hostname', 'status', 'status_reason', 'location_id'])
            ->where('disabled', 0)
            ->where('ignore', 0);

        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return [];
            }
            $qb->whereIn('device_id', $this->allowedDeviceIds);
        }

        if (! empty($args['device_id'])) {
            $qb->where('device_id', (int) $args['device_id']);
        }
        if (! empty($args['hostname_contains'])) {
            $qb->where('hostname', 'like', '%'.trim((string) $args['hostname_contains']).'%');
        }
        if (! empty($args['location']) && EnterpriseDbGuard::hasTable('locations')) {
            $locIds = DB::table('locations')->where('location', 'like', '%'.trim((string) $args['location']).'%')->pluck('id')->all();
            if ($locIds === []) {
                return [];
            }
            $qb->whereIn('location_id', $locIds);
        }

        return $qb->limit($limit)->get()->map(static fn ($r) => (array) $r)->all();
    }
}
