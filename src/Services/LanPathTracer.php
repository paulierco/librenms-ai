<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Device;
use App\Models\Port;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Deterministic LAN Forwarding-Path Calculation & Verification Engine (v2.23.0).
 *
 * Combines LibreNMS ARP (`ipv4_mac`), FDB (`ports_fdb`), NAC (`ports_nac`),
 * LLDP/CDP topology (`links`), VLANs (`ports_vlans`), LACP/LAG (`ports_stack`),
 * STP (`ports_stp`), interface errors/discards (`ports`), optical DDM (`sensors`),
 * L3 routing (`route`), and optional Nautobot cables to deterministically compute
 * and verify the hop-by-hop forwarding path between two endpoints — never invented by the LLM.
 *
 * v2.23.0 Enhancements (Section 4.1–4.4):
 *   - 4.1: Forwarding-state-aware path calculation (avoids STP-blocked/down links) & 5 explicit path types
 *   - 4.2: 5-state VLAN consistency verification (consistent | mismatch | missing | tagging_mismatch | unknown)
 *   - 4.3: Site-scoped cached topology discovery with outward expansion & explicit truncation warnings
 *   - 4.4: Parallel link & LACP aggregate modeling (logical LAG, active/inactive members, min-links, capacity, errors, optics)
 */
final class LanPathTracer
{
    private const MAX_HOPS = 10;
    private const DEFAULT_LINK_LIMIT = 15000;

    // 4.1: 5 Explicit Path Types (visible to both LLM and user)
    public const PATH_TYPE_TOPOLOGY = 'topology_path';
    public const PATH_TYPE_CANDIDATE_L2 = 'candidate_l2_path';
    public const PATH_TYPE_VERIFIED_L2 = 'verified_l2_path';
    public const PATH_TYPE_CANDIDATE_L3 = 'candidate_l3_path';
    public const PATH_TYPE_OBSERVED = 'observed_path';

    // 4.2: 5 Explicit VLAN Consistency States
    public const VLAN_STATE_CONSISTENT = 'consistent';
    public const VLAN_STATE_MISMATCH = 'mismatch';
    public const VLAN_STATE_MISSING = 'missing';
    public const VLAN_STATE_TAGGING_MISMATCH = 'tagging_mismatch';
    public const VLAN_STATE_UNKNOWN = 'unknown';

    /** @var array<string, array{graph: array<int, array<int, array<string, mixed>>>, meta: array<string, mixed>, loaded_at: int}> */
    private static array $topologyCache = [];

    /**
     * @param array<int, int>|null $allowedDeviceIds Null = full access, array = RBAC-scoped device IDs
     */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
        private readonly mixed $user = null,
    ) {
    }

    /**
     * Invalidates cached per-site/global topology graphs (call when discovery changes).
     */
    public static function invalidateTopologyCache(?string $cacheKey = null): void
    {
        if ($cacheKey === null) {
            self::$topologyCache = [];
        } else {
            unset(self::$topologyCache[$cacheKey]);
        }
    }

    /**
     * Traces and verifies the deterministic forwarding path between $source and $destination.
     *
     * @return array<string, mixed>
     */
    public function trace(string $source, string $destination, ?int $vlanHint = null): array
    {
        if (! class_exists(DB::class)) {
            throw new RuntimeException('Laravel DB facade not available for LAN path tracing.');
        }

        $src = $this->resolveEndpoint(trim($source));
        $dst = $this->resolveEndpoint(trim($destination));

        $anomalies = [];
        foreach ([$src, $dst] as $epLabel => $ep) {
            $tag = $epLabel === 0 ? 'source' : 'destination';
            if (! empty($ep['mac_movement']['detected'])) {
                $anomalies[] = [
                    'severity' => 'warning',
                    'check' => 'mac_movement',
                    'hop' => $ep['hostname'] ?? $tag,
                    'detail' => sprintf(
                        'MAC %s observed on %d non-uplink access ports: %s',
                        $ep['mac'] ?? '',
                        count((array) ($ep['mac_movement']['ports'] ?? [])),
                        implode(', ', array_map(
                            static fn (array $p): string => ($p['hostname'] ?? '').':'.($p['ifName'] ?? ''),
                            (array) ($ep['mac_movement']['ports'] ?? [])
                        ))
                    ),
                ];
            }
        }

        if (empty($src['device_id']) || empty($dst['device_id'])) {
            return [
                'source' => 'deterministic_lan_tracer',
                'path_found' => false,
                'reason' => empty($src['device_id'])
                    ? "Could not locate source endpoint '{$source}' in LibreNMS ARP/FDB/NAC/devices."
                    : "Could not locate destination endpoint '{$destination}' in LibreNMS ARP/FDB/NAC/devices.",
                'source_endpoint' => $src,
                'destination_endpoint' => $dst,
                'anomalies' => $anomalies,
            ];
        }

        $srcDevId = (int) $src['device_id'];
        $dstDevId = (int) $dst['device_id'];
        $activeVlan = $vlanHint ?? ($src['vlan'] ?? ($dst['vlan'] ?? null));
        $isInterVlan = ($src['vlan'] !== null && $dst['vlan'] !== null && (int) $src['vlan'] !== (int) $dst['vlan']);

        // 4.3: Site-scoped topology discovery first, expanding outward to global only when needed
        $topo = $this->loadTopologyWithExpansion($srcDevId, $dstDevId);
        $graph = $topo['graph'];
        $topoMeta = $topo['meta'];

        if (! empty($topoMeta['truncated']) && ! empty($topoMeta['warning'])) {
            $anomalies[] = [
                'severity' => 'warning',
                'check' => 'incomplete_topology',
                'hop' => 'topology_graph',
                'detail' => (string) $topoMeta['warning'],
            ];
        }

        // 4.1: Forwarding-aware path selection (prefers UP + STP-forwarding + VLAN-compatible links over blocked links)
        $pathCalc = self::findForwardingPath($graph, $srcDevId, $dstDevId, self::MAX_HOPS);
        $devicePath = $pathCalc['path'];

        if ($devicePath === []) {
            return [
                'source' => 'deterministic_lan_tracer',
                'path_found' => false,
                'reason' => sprintf(
                    'No active LLDP/CDP path found within %d hops between %s (device_id=%d) and %s (device_id=%d).',
                    self::MAX_HOPS,
                    $src['hostname'] ?? $source,
                    $srcDevId,
                    $dst['hostname'] ?? $destination,
                    $dstDevId
                ),
                'topology_metadata' => $topoMeta,
                'source_endpoint' => $src,
                'destination_endpoint' => $dst,
                'anomalies' => $anomalies,
            ];
        }

        // Load device metadata for every hop in the path
        $devRows = DB::table('devices')
            ->select(['device_id', 'hostname', 'sysName', 'os', 'hardware', 'status'])
            ->whereIn('device_id', $devicePath)
            ->get()
            ->keyBy('device_id');

        $hops = [];
        $nautobotAvailable = class_exists('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService')
            && (bool) (SettingsStore::get('enabled_bridges', [])['nautobot'] ?? true);

        $hopCount = count($devicePath);
        for ($i = 0; $i < $hopCount; $i++) {
            $devId = $devicePath[$i];
            $dev = $devRows->get($devId);
            $hostname = (string) ($dev->hostname ?? $dev->sysName ?? ('device_'.$devId));

            // Identify ingress port & egress port for this hop (4.4: parallel link / LACP-aware selection)
            $ingressPortId = ($i === 0) ? ($src['port_id'] ?? null) : null;
            $egressPortId = ($i === $hopCount - 1) ? ($dst['port_id'] ?? null) : null;
            $linkToNext = null;
            $aggregateToNext = null;

            if ($i > 0) {
                $prevId = $devicePath[$i - 1];
                $revEdge = self::findBestEdge($graph, $devId, $prevId);
                if ($revEdge !== null && ! empty($revEdge['local_port_id'])) {
                    $ingressPortId = (int) $revEdge['local_port_id'];
                }
            }
            if ($i < $hopCount - 1) {
                $nextId = $devicePath[$i + 1];
                $parallelEdges = self::collectEdgesBetween($graph, $devId, $nextId);
                if ($parallelEdges !== []) {
                    $aggregateToNext = self::evaluateParallelLinks($parallelEdges);
                    $fwdEdge = $aggregateToNext['selected_edge'];
                    if ($fwdEdge !== null) {
                        $egressPortId = ! empty($fwdEdge['local_port_id']) ? (int) $fwdEdge['local_port_id'] : null;
                        $linkToNext = $fwdEdge;
                    }
                    if ($aggregateToNext['status'] === 'degraded') {
                        $anomalies[] = [
                            'severity' => 'warning',
                            'check' => 'lacp_aggregate_degraded',
                            'hop' => $hostname,
                            'detail' => sprintf(
                                'Aggregate/parallel link %s has %d/%d active members (inactive: %d, capacity: %s).',
                                $aggregateToNext['aggregate_name'],
                                $aggregateToNext['active_members'],
                                $aggregateToNext['total_members'],
                                $aggregateToNext['inactive_members'],
                                self::formatBps($aggregateToNext['aggregate_capacity_bps'])
                            ),
                        ];
                    } elseif ($aggregateToNext['status'] === 'down') {
                        $anomalies[] = [
                            'severity' => 'critical',
                            'check' => 'lacp_aggregate_down',
                            'hop' => $hostname,
                            'detail' => sprintf(
                                'Aggregate/parallel link %s is DOWN (%d/%d active members, min_links=%d).',
                                $aggregateToNext['aggregate_name'],
                                $aggregateToNext['active_members'],
                                $aggregateToNext['total_members'],
                                $aggregateToNext['min_links']
                            ),
                        ];
                    }
                }
            }

            $hopVlan = ($i === $hopCount - 1 && $dst['vlan'] !== null) ? (int) $dst['vlan'] : ($activeVlan !== null ? (int) $activeVlan : null);
            $ingressAudit = $ingressPortId !== null ? $this->auditPort($devId, $ingressPortId, $hopVlan, $nautobotAvailable) : null;
            $egressAudit = ($egressPortId !== null && $egressPortId !== $ingressPortId)
                ? $this->auditPort($devId, $egressPortId, $hopVlan, $nautobotAvailable)
                : $ingressAudit;

            // L3 routing check (longest-prefix match toward destination IP)
            $routeMatch = ! empty($dst['ip']) ? $this->lookupRouteForIp($devId, (string) $dst['ip']) : null;

            $hopFlags = [];
            foreach (['ingress' => $ingressAudit, 'egress' => $egressAudit] as $dir => $pa) {
                if ($pa === null) {
                    continue;
                }
                foreach ((array) ($pa['issues'] ?? []) as $iss) {
                    $hopFlags[] = $dir.': '.$iss['detail'];
                    $anomalies[] = [
                        'severity' => $iss['severity'],
                        'check' => $iss['check'],
                        'hop' => $hostname,
                        'port' => $pa['ifName'] ?? '',
                        'detail' => $iss['detail'],
                    ];
                }
            }

            if ($dev !== null && (int) ($dev->status ?? 1) === 0) {
                $hopFlags[] = 'Device is DOWN';
                $anomalies[] = [
                    'severity' => 'critical',
                    'check' => 'device_status',
                    'hop' => $hostname,
                    'detail' => "Device {$hostname} is currently DOWN in LibreNMS.",
                ];
            }

            $hops[] = [
                'hop_index' => $i + 1,
                'device_id' => $devId,
                'hostname' => $hostname,
                'os' => (string) ($dev->os ?? ''),
                'hardware' => (string) ($dev->hardware ?? ''),
                'device_up' => (int) ($dev->status ?? 1) === 1,
                'vlan_checked' => $hopVlan,
                'ingress_port' => $ingressAudit,
                'egress_port' => $egressAudit,
                'link_to_next' => $linkToNext !== null ? [
                    'protocol' => $linkToNext['protocol'] ?? 'lldp',
                    'remote_device_id' => $linkToNext['to'],
                    'remote_port' => $linkToNext['remote_port'] ?? '',
                    'aggregate' => $aggregateToNext !== null ? [
                        'is_aggregate' => $aggregateToNext['is_aggregate'],
                        'aggregate_name' => $aggregateToNext['aggregate_name'],
                        'status' => $aggregateToNext['status'],
                        'active_members' => $aggregateToNext['active_members'],
                        'inactive_members' => $aggregateToNext['inactive_members'],
                        'total_members' => $aggregateToNext['total_members'],
                        'min_links' => $aggregateToNext['min_links'],
                        'aggregate_capacity_bps' => $aggregateToNext['aggregate_capacity_bps'],
                    ] : null,
                ] : null,
                'l3_route_to_dest' => $routeMatch,
                'flags' => array_values(array_unique($hopFlags)),
            ];
        }

        // 4.2: 5-state cross-link VLAN consistency verification between consecutive hops
        $linkChecks = [];
        for ($i = 0; $i < count($hops) - 1; $i++) {
            $a = $hops[$i];
            $b = $hops[$i + 1];
            $checkVlan = $activeVlan !== null ? (int) $activeVlan : null;
            $consistency = self::verifyLinkVlanConsistency(
                $a['egress_port']['vlan_state'] ?? null,
                $b['ingress_port']['vlan_state'] ?? null,
                $checkVlan
            );
            if (! $consistency['ok'] && $consistency['issue'] !== null) {
                $anomalies[] = [
                    'severity' => $consistency['severity'],
                    'check' => 'vlan_consistency',
                    'hop' => $a['hostname'].' <-> '.$b['hostname'],
                    'detail' => $consistency['issue'],
                ];
            }
            $linkChecks[] = [
                'from' => $a['hostname'].':'.($a['egress_port']['ifName'] ?? '?'),
                'to' => $b['hostname'].':'.($b['ingress_port']['ifName'] ?? '?'),
                'vlan' => $checkVlan,
                'state' => $consistency['state'],
                'status' => $consistency['state'],
                'detail' => $consistency['issue'] ?? 'VLAN membership and tagging consistent on both ends',
            ];
        }

        // 4.1: Classify explicit path type based on actual forwarding, VLAN, FDB & L3 evidence
        $hasFdbEvidence = (! empty($src['mac']) && ! empty($src['port_id'])) || (! empty($dst['mac']) && ! empty($dst['port_id']));
        $pathTypeInfo = self::classifyPathType($hops, $linkChecks, $isInterVlan, $hasFdbEvidence, false);

        $mermaid = self::buildMermaidDiagram($src, $dst, $hops, $pathTypeInfo['path_type_label']);

        return [
            'source' => 'deterministic_lan_tracer',
            'path_found' => true,
            'path_type' => $pathTypeInfo['path_type'],
            'path_type_label' => $pathTypeInfo['path_type_label'],
            'path_type_reason' => $pathTypeInfo['reason'],
            'avoided_blocked_links' => $pathCalc['avoided_blocked_links'],
            'physical_shortest_hop_count' => count($pathCalc['physical_shortest_path']),
            'hop_count' => count($hops),
            'forwarding_mode' => $isInterVlan ? 'L3_inter_vlan' : 'L2_or_same_vlan',
            'active_vlan' => $activeVlan,
            'topology_metadata' => $topoMeta,
            'source_endpoint' => $src,
            'destination_endpoint' => $dst,
            'hops' => $hops,
            'link_vlan_checks' => $linkChecks,
            'anomaly_count' => count($anomalies),
            'anomalies' => $anomalies,
            'mermaid' => $mermaid,
        ];
    }

    /**
     * Pure deterministic BFS shortest-path over an adjacency list (physical topology path).
     *
     * @param array<int, array<int, array<string, mixed>>> $graph
     * @return array<int, int>
     */
    public static function shortestPathBfs(array $graph, int $startId, int $endId, int $maxHops = self::MAX_HOPS): array
    {
        if ($startId === $endId) {
            return [$startId];
        }

        $visited = [$startId => true];
        $queue = [[$startId]];

        while ($queue !== []) {
            $path = array_shift($queue);
            $node = $path[count($path) - 1];
            if (count($path) > $maxHops) {
                continue;
            }
            foreach ($graph[$node] ?? [] as $edge) {
                $next = (int) ($edge['to'] ?? 0);
                if ($next <= 0 || isset($visited[$next])) {
                    continue;
                }
                $nextPath = array_merge($path, [$next]);
                if ($next === $endId) {
                    return $nextPath;
                }
                $visited[$next] = true;
                $queue[] = $nextPath;
            }
        }

        return [];
    }

    /**
     * Forwarding-state-aware path calculation (4.1):
     * Uses Dijkstra over the topology graph, preferring active UP, STP-forwarding,
     * VLAN-compatible, FDB-verified links over STP-blocked or down links so traffic
     * routed around a blocked link (e.g. Access -> Core 2 -> Server instead of blocked Core 1)
     * is accurately selected.
     *
     * @param array<int, array<int, array<string, mixed>>> $graph
     * @return array{path: array<int, int>, physical_shortest_path: array<int, int>, avoided_blocked_links: bool, total_cost: float}
     */
    public static function findForwardingPath(array $graph, int $startId, int $endId, int $maxHops = self::MAX_HOPS): array
    {
        $physicalShortest = self::shortestPathBfs($graph, $startId, $endId, $maxHops);
        if ($startId === $endId) {
            return [
                'path' => [$startId],
                'physical_shortest_path' => [$startId],
                'avoided_blocked_links' => false,
                'total_cost' => 0.0,
            ];
        }
        if ($physicalShortest === []) {
            return [
                'path' => [],
                'physical_shortest_path' => [],
                'avoided_blocked_links' => false,
                'total_cost' => INF,
            ];
        }

        // Dijkstra with forwarding-state weights (evaluating best parallel edge between each neighbor pair)
        $dist = [$startId => 0.0];
        $prev = [];
        $hops = [$startId => 0];
        $unvisited = [$startId => 0.0];

        while ($unvisited !== []) {
            asort($unvisited, SORT_NUMERIC);
            $u = (int) array_key_first($unvisited);
            $uCost = $unvisited[$u];
            unset($unvisited[$u]);

            if ($u === $endId) {
                break;
            }
            if (($hops[$u] ?? 0) >= $maxHops) {
                continue;
            }

            // Group parallel edges per neighbor so an active LAG member is used instead of a down member
            $byNeighbor = [];
            foreach ($graph[$u] ?? [] as $edge) {
                $v = (int) ($edge['to'] ?? 0);
                if ($v > 0 && $v !== $u) {
                    $byNeighbor[$v][] = $edge;
                }
            }

            foreach ($byNeighbor as $v => $edges) {
                $bestCost = INF;
                foreach ($edges as $edge) {
                    $c = self::edgeForwardingCost($edge);
                    if ($c < $bestCost) {
                        $bestCost = $c;
                    }
                }
                $alt = $uCost + $bestCost;
                if (! isset($dist[$v]) || $alt < $dist[$v]) {
                    $dist[$v] = $alt;
                    $prev[$v] = $u;
                    $hops[$v] = ($hops[$u] ?? 0) + 1;
                    $unvisited[$v] = $alt;
                }
            }
        }

        if (! isset($dist[$endId])) {
            return [
                'path' => $physicalShortest,
                'physical_shortest_path' => $physicalShortest,
                'avoided_blocked_links' => false,
                'total_cost' => (float) max(0, count($physicalShortest) - 1),
            ];
        }

        $path = [];
        $cur = $endId;
        while (isset($prev[$cur])) {
            array_unshift($path, $cur);
            $cur = $prev[$cur];
        }
        array_unshift($path, $startId);

        $avoidedBlocked = $path !== $physicalShortest;

        return [
            'path' => $path,
            'physical_shortest_path' => $physicalShortest,
            'avoided_blocked_links' => $avoidedBlocked,
            'total_cost' => (float) $dist[$endId],
        ];
    }

    /**
     * Classifies a traced path into one of 5 explicit path types (4.1).
     *
     * @param array<int, array<string, mixed>> $hops
     * @param array<int, array<string, mixed>> $linkChecks
     * @return array{path_type: string, path_type_label: string, reason: string}
     */
    public static function classifyPathType(
        array $hops,
        array $linkChecks,
        bool $isInterVlan,
        bool $hasFdbEvidence = false,
        bool $hasLiveObservedEvidence = false
    ): array {
        if ($hasLiveObservedEvidence) {
            return [
                'path_type' => self::PATH_TYPE_OBSERVED,
                'path_type_label' => 'Observed path',
                'reason' => 'Supported by live diagnostic evidence (e.g. MTR/traceroute/SSH).',
            ];
        }

        $hasL3Route = false;
        $hasBlockedOrDown = false;
        $hasStpForwardingEvidence = false;

        foreach ($hops as $h) {
            if (! empty($h['l3_route_to_dest'])) {
                $hasL3Route = true;
            }
            if (empty($h['device_up'])) {
                $hasBlockedOrDown = true;
            }
            foreach (['ingress_port', 'egress_port'] as $dir) {
                $p = $h[$dir] ?? null;
                if (! is_array($p)) {
                    continue;
                }
                if (($p['oper_status'] ?? 'up') !== 'up') {
                    $hasBlockedOrDown = true;
                }
                $stpSt = strtolower((string) ($p['stp']['state'] ?? ''));
                if ($stpSt === 'forwarding') {
                    $hasStpForwardingEvidence = true;
                } elseif ($stpSt !== '' && $stpSt !== 'disabled') {
                    $hasBlockedOrDown = true;
                }
            }
        }

        if ($isInterVlan && $hasL3Route) {
            return [
                'path_type' => self::PATH_TYPE_CANDIDATE_L3,
                'path_type_label' => 'Candidate L3 path',
                'reason' => 'Derived from L3 routing table longest-prefix match and next-hop information.',
            ];
        }

        $allVlansConsistent = $linkChecks !== [];
        foreach ($linkChecks as $lc) {
            if (($lc['state'] ?? $lc['status'] ?? '') !== self::VLAN_STATE_CONSISTENT) {
                $allVlansConsistent = false;
                break;
            }
        }

        if (! $hasBlockedOrDown && $allVlansConsistent && ($hasFdbEvidence || $hasStpForwardingEvidence)) {
            return [
                'path_type' => self::PATH_TYPE_VERIFIED_L2,
                'path_type_label' => 'Verified L2 path',
                'reason' => 'Supported by FDB/STP forwarding-state evidence and consistent VLAN membership.',
            ];
        }

        if (! $hasBlockedOrDown && $allVlansConsistent) {
            return [
                'path_type' => self::PATH_TYPE_CANDIDATE_L2,
                'path_type_label' => 'Candidate L2 path',
                'reason' => 'VLAN-compatible candidate path across active links (awaiting FDB/forwarding confirmation).',
            ];
        }

        return [
            'path_type' => self::PATH_TYPE_TOPOLOGY,
            'path_type_label' => 'Topology path',
            'reason' => 'Physical LLDP/CDP connectivity only (forwarding/VLAN state unverified, blocked, or incomplete).',
        ];
    }

    /**
     * 5-state deterministic VLAN consistency verification across an inter-switch link (4.2):
     *   - consistent       : VLAN present on both sides with matching tagging
     *   - mismatch         : VLAN present on only one side
     *   - missing          : VLAN absent on both sides (when both sides have polled VLAN data)
     *   - tagging_mismatch : VLAN present on both sides but tagged vs untagged differs
     *   - unknown          : Insufficient polling data (unknown VLAN or either side unpolled — e.g. AOS6 vs AOS8)
     *
     * @param array<string, mixed>|null $sideA
     * @param array<string, mixed>|null $sideB
     * @return array{ok: bool, state: string, severity: string, issue: ?string}
     */
    public static function verifyLinkVlanConsistency(?array $sideA, ?array $sideB, ?int $vlan): array
    {
        if ($vlan === null || $sideA === null || $sideB === null) {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_UNKNOWN,
                'severity' => 'warning',
                'issue' => $vlan === null
                    ? 'Target VLAN is unknown; link VLAN consistency cannot be verified.'
                    : "Insufficient VLAN polling data on one or both ends for VLAN {$vlan}.",
            ];
        }

        $aPolled = array_key_exists('polled', $sideA) ? (bool) $sideA['polled'] : true;
        $bPolled = array_key_exists('polled', $sideB) ? (bool) $sideB['polled'] : true;
        if (! $aPolled || ! $bPolled) {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_UNKNOWN,
                'severity' => 'warning',
                'issue' => "Insufficient VLAN polling data for VLAN {$vlan} (one or both sides did not report VLAN table entries).",
            ];
        }

        $aHas = ! empty($sideA['present']);
        $bHas = ! empty($sideB['present']);

        if (! $aHas && ! $bHas) {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_MISSING,
                'severity' => 'critical',
                'issue' => "VLAN {$vlan} is absent on BOTH ends of the link (trunk does not carry VLAN {$vlan}).",
            ];
        }

        if ($aHas !== $bHas) {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_MISMATCH,
                'severity' => 'critical',
                'issue' => "VLAN {$vlan} is present on one end of the link but missing on the peer end.",
            ];
        }

        $aMode = strtolower((string) ($sideA['mode'] ?? 'unknown'));
        $bMode = strtolower((string) ($sideB['mode'] ?? 'unknown'));
        if ($aMode === 'unknown' || $bMode === 'unknown') {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_UNKNOWN,
                'severity' => 'warning',
                'issue' => "VLAN {$vlan} is present on both ends, but tagging mode (tagged/untagged) is unknown on one or both sides.",
            ];
        }
        if ($aMode !== $bMode) {
            return [
                'ok' => false,
                'state' => self::VLAN_STATE_TAGGING_MISMATCH,
                'severity' => 'critical',
                'issue' => "VLAN {$vlan} tagging mismatch across link ({$aMode} vs {$bMode}).",
            ];
        }

        return [
            'ok' => true,
            'state' => self::VLAN_STATE_CONSISTENT,
            'severity' => 'info',
            'issue' => null,
        ];
    }

    /**
     * Evaluates all parallel physical/LACP links between two switches (4.4):
     * models logical aggregate interface, active vs inactive members, min-links,
     * aggregate capacity, member errors, optical warnings, and selects the healthiest
     * active forwarding member (never blindly returning a down first member).
     *
     * @param array<int, array<string, mixed>> $edges
     * @return array{
     *   is_aggregate: bool,
     *   aggregate_name: string,
     *   status: string,
     *   total_members: int,
     *   active_members: int,
     *   inactive_members: int,
     *   min_links: int,
     *   aggregate_capacity_bps: int,
     *   total_member_errors: int,
     *   optical_warnings: int,
     *   members: array<int, array<string, mixed>>,
     *   selected_edge: ?array<string, mixed>
     * }
     */
    public static function evaluateParallelLinks(array $edges, int $minLinks = 1): array
    {
        $minLinks = max(1, $minLinks);
        if ($edges === []) {
            return [
                'is_aggregate' => false,
                'aggregate_name' => '',
                'status' => 'down',
                'total_members' => 0,
                'active_members' => 0,
                'inactive_members' => 0,
                'min_links' => $minLinks,
                'aggregate_capacity_bps' => 0,
                'total_member_errors' => 0,
                'optical_warnings' => 0,
                'members' => [],
                'selected_edge' => null,
            ];
        }

        $active = 0;
        $inactive = 0;
        $capacityBps = 0;
        $totalErrors = 0;
        $opticalWarnings = 0;
        $members = [];
        $aggName = '';
        $bestEdge = null;
        $bestScore = -INF;

        foreach ($edges as $edge) {
            $oper = strtolower((string) ($edge['oper_status'] ?? 'up'));
            $stp = strtolower((string) ($edge['stp_state'] ?? 'forwarding'));
            $isUp = $oper === 'up';
            $isForwarding = $stp === '' || $stp === 'forwarding' || $stp === 'disabled';
            $speed = (int) ($edge['ifSpeed'] ?? 0);
            $errs = (int) ($edge['in_errors_delta'] ?? 0) + (int) ($edge['out_errors_delta'] ?? 0);
            $optDbm = isset($edge['optical_dbm']) && is_numeric($edge['optical_dbm']) ? (float) $edge['optical_dbm'] : null;
            $optWarn = $optDbm !== null && $optDbm <= -14.0;

            if ($aggName === '' && ! empty($edge['aggregate_name'])) {
                $aggName = (string) $edge['aggregate_name'];
            }

            if ($isUp && $isForwarding) {
                $active++;
                $capacityBps += max(0, $speed);
            } else {
                $inactive++;
            }
            $totalErrors += max(0, $errs);
            if ($optWarn) {
                $opticalWarnings++;
            }

            $members[] = [
                'local_port_id' => (int) ($edge['local_port_id'] ?? 0),
                'ifName' => (string) ($edge['local_port'] ?? $edge['ifName'] ?? ''),
                'remote_port' => (string) ($edge['remote_port'] ?? ''),
                'oper_status' => $oper,
                'stp_state' => $stp,
                'speed_bps' => $speed,
                'errors_delta' => $errs,
                'optical_dbm' => $optDbm,
            ];

            // Score candidate edge: UP + forwarding >> errors >> higher speed
            $score = ($isUp ? 1000.0 : 0.0)
                + ($isForwarding ? 500.0 : 0.0)
                - min(200.0, (float) $errs)
                - ($optWarn ? 50.0 : 0.0)
                + min(100.0, $speed / 1_000_000_000.0);

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestEdge = $edge;
            }
        }

        $total = count($edges);
        $isAggregate = $total > 1 || $aggName !== '';
        if ($aggName === '') {
            $aggName = $total > 1 ? "Parallel/LAG ({$total} members)" : (string) ($bestEdge['local_port'] ?? $bestEdge['ifName'] ?? 'link');
        }

        $status = 'healthy';
        if ($active < $minLinks) {
            $status = 'down';
        } elseif ($inactive > 0) {
            $status = 'degraded';
        }

        return [
            'is_aggregate' => $isAggregate,
            'aggregate_name' => $aggName,
            'status' => $status,
            'total_members' => $total,
            'active_members' => $active,
            'inactive_members' => $inactive,
            'min_links' => $minLinks,
            'aggregate_capacity_bps' => $capacityBps,
            'total_member_errors' => $totalErrors,
            'optical_warnings' => $opticalWarnings,
            'members' => $members,
            'selected_edge' => $bestEdge,
        ];
    }

    /**
     * Pure-PHP deterministic longest-prefix IPv4 route matcher.
     *
     * @param array<int, array<string, mixed>> $routes
     * @return array<string, mixed>|null
     */
    public static function matchLongestPrefix(string $destIp, array $routes): ?array
    {
        $destLong = ip2long($destIp);
        if ($destLong === false) {
            return null;
        }

        $best = null;
        $bestPrefixLen = -1;

        foreach ($routes as $r) {
            $net = trim((string) ($r['ipRouteDest'] ?? ''));
            $mask = trim((string) ($r['ipRouteMask'] ?? ''));
            $netLong = ip2long($net);
            if ($netLong === false) {
                continue;
            }

            if (is_numeric($mask)) {
                $prefixLen = max(0, min(32, (int) $mask));
                $maskLong = $prefixLen === 0 ? 0 : (~0 << (32 - $prefixLen));
            } else {
                $maskLong = ip2long($mask);
                if ($maskLong === false) {
                    continue;
                }
                $prefixLen = substr_count(decbin($maskLong & 0xFFFFFFFF), '1');
            }

            if (($destLong & $maskLong) === ($netLong & $maskLong) && $prefixLen > $bestPrefixLen) {
                $bestPrefixLen = $prefixLen;
                $best = [
                    'destination' => $net.'/'.$prefixLen,
                    'next_hop' => (string) ($r['ipRouteNextHop'] ?? ''),
                    'proto' => (string) ($r['ipRouteProto'] ?? ''),
                    'metric' => (string) ($r['ipRouteMetric'] ?? ''),
                ];
            }
        }

        return $best;
    }

    /**
     * Builds a deterministic Mermaid flowchart TD diagram of the traced LAN path.
     *
     * @param array<string, mixed> $src
     * @param array<string, mixed> $dst
     * @param array<int, array<string, mixed>> $hops
     */
    public static function buildMermaidDiagram(array $src, array $dst, array $hops, string $pathTypeLabel = ''): string
    {
        $lines = ['flowchart TD'];
        if ($pathTypeLabel !== '') {
            $lines[] = '    %% Path type: '.self::escMermaid($pathTypeLabel);
        }
        $srcLabel = self::escMermaid(($src['label'] ?? $src['query'] ?? 'Source').(! empty($src['ip']) ? '\n'.$src['ip'] : ''));
        $dstLabel = self::escMermaid(($dst['label'] ?? $dst['query'] ?? 'Destination').(! empty($dst['ip']) ? '\n'.$dst['ip'] : ''));

        $lines[] = "    SRC[\"{$srcLabel}\"]";
        $prevNode = 'SRC';

        foreach ($hops as $idx => $h) {
            $nid = 'H'.($idx + 1);
            $portStr = (string) ($h['ingress_port']['ifName'] ?? ($h['egress_port']['ifName'] ?? ''));
            $vlanStr = $h['vlan_checked'] !== null ? ('VLAN '.$h['vlan_checked']) : '';
            $sub = trim(implode(' · ', array_filter([$portStr, $vlanStr])));
            $flagLine = ! empty($h['flags']) ? ('\n⚠ '.implode('; ', array_slice($h['flags'], 0, 2))) : '';
            $label = self::escMermaid(($h['hostname'] ?? $nid).($sub !== '' ? '\n'.$sub : '').$flagLine);
            $lines[] = "    {$nid}[\"{$label}\"]";
            if (! empty($h['flags'])) {
                $lines[] = "    style {$nid} fill:#451a03,stroke:#f59e0b,color:#fef3c7";
            }
            $lines[] = "    {$prevNode} --> {$nid}";
            $prevNode = $nid;
        }

        $lines[] = "    DST[\"{$dstLabel}\"]";
        $lines[] = "    {$prevNode} --> DST";

        return implode("\n", $lines);
    }

    private static function edgeForwardingCost(array $edge): float
    {
        $cost = ! empty($edge['fdb_verified']) ? 0.5 : 1.0;

        $oper = strtolower((string) ($edge['oper_status'] ?? 'up'));
        if ($oper !== '' && $oper !== 'up') {
            $cost += 1000.0;
        }

        $stp = strtolower((string) ($edge['stp_state'] ?? ''));
        if ($stp !== '' && ! in_array($stp, ['forwarding', 'disabled'], true)) {
            $cost += 500.0;
        }

        if (array_key_exists('vlan_compatible', $edge) && $edge['vlan_compatible'] === false) {
            $cost += 250.0;
        }

        return $cost;
    }

    /** @return array<string, mixed> */
    private function resolveEndpoint(string $query): array
    {
        $out = [
            'query' => $query,
            'label' => $query,
            'ip' => null,
            'mac' => null,
            'device_id' => null,
            'hostname' => null,
            'port_id' => null,
            'ifName' => null,
            'vlan' => null,
            'mac_movement' => ['detected' => false, 'ports' => []],
        ];

        // 1. Direct match against a LibreNMS device (by device_id, hostname, sysName, or IP)
        $devQb = DB::table('devices')->select(['device_id', 'hostname', 'sysName', 'ip']);
        $this->scopeByDevice($devQb, 'device_id');
        if (ctype_digit($query)) {
            $devQb->where('device_id', (int) $query);
        } else {
            $packedIp = filter_var($query, FILTER_VALIDATE_IP) !== false ? @inet_pton($query) : false;
            $devQb->where(static function ($w) use ($query, $packedIp): void {
                $w->where('hostname', $query)->orWhere('sysName', $query)->orWhere('display', $query);
                if (is_string($packedIp) && $packedIp !== '') {
                    $w->orWhere('ip', $packedIp);
                }
            });
        }
        $directDev = $devQb->first();
        if ($directDev !== null) {
            $out['device_id'] = (int) $directDev->device_id;
            $out['hostname'] = (string) ($directDev->hostname ?: $directDev->sysName);
            $out['label'] = $out['hostname'];
            if (! empty($directDev->ip) && is_string($directDev->ip)) {
                $ipStr = (strlen($directDev->ip) === 4 || strlen($directDev->ip) === 16) ? @inet_ntop($directDev->ip) : $directDev->ip;
                if (is_string($ipStr)) {
                    $out['ip'] = $ipStr;
                }
            }

            return $out;
        }

        // 2. Endpoint resolution via ARP -> NAC -> FDB (non-uplink edge switchport)
        $isIp = filter_var($query, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', $query) ?? '');
        $isMac = strlen($cleanMac) === 12;

        if ($isIp) {
            $out['ip'] = $query;
            $arp = DB::table('ipv4_mac')->select(['mac_address', 'device_id', 'port_id'])->where('ipv4_address', $query)->first();
            if ($arp !== null && ! empty($arp->mac_address)) {
                $cleanMac = strtolower(preg_replace('/[^a-f0-9]/i', '', (string) $arp->mac_address) ?? '');
                $isMac = strlen($cleanMac) === 12;
                $out['mac'] = (string) $arp->mac_address;
            }
        } elseif ($isMac) {
            $out['mac'] = $query;
            $arp = DB::table('ipv4_mac')
                ->select(['ipv4_address'])
                ->whereRaw('LOWER(REPLACE(REPLACE(REPLACE(mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac])
                ->first();
            if ($arp !== null && ! empty($arp->ipv4_address)) {
                $out['ip'] = (string) $arp->ipv4_address;
            }
        }

        if ($isMac) {
            $fdbQb = DB::table('ports_fdb as f')
                ->join('devices as d', 'd.device_id', '=', 'f.device_id')
                ->join('ports as p', 'p.port_id', '=', 'f.port_id')
                ->leftJoin('vlans as v', 'v.vlan_id', '=', 'f.vlan_id')
                ->select(['f.device_id', 'd.hostname', 'f.port_id', 'p.ifName', 'v.vlan_vlan as vlan', 'p.ifVlan'])
                ->whereRaw('LOWER(REPLACE(REPLACE(REPLACE(f.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
            $this->scopeByDevice($fdbQb, 'f.device_id');
            $fdbRows = $fdbQb->limit(30)->get()->map(static fn ($r) => (array) $r)->all();

            $portIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['port_id'], $fdbRows)));
            $uplinkSet = [];
            if ($portIds !== []) {
                foreach (DB::table('links')->where('active', 1)->whereIn('local_port_id', $portIds)->pluck('local_port_id') as $lpid) {
                    $uplinkSet[(int) $lpid] = true;
                }
            }

            $edgePorts = array_values(array_filter($fdbRows, static fn (array $r): bool => ! isset($uplinkSet[(int) $r['port_id']])));
            if (count($edgePorts) > 1) {
                $out['mac_movement'] = ['detected' => true, 'ports' => array_slice($edgePorts, 0, 6)];
            }
            $chosen = $edgePorts[0] ?? ($fdbRows[0] ?? null);
            if ($chosen !== null) {
                $out['device_id'] = (int) $chosen['device_id'];
                $out['hostname'] = (string) $chosen['hostname'];
                $out['port_id'] = (int) $chosen['port_id'];
                $out['ifName'] = (string) $chosen['ifName'];
                $vlanVal = $chosen['vlan'] ?? $chosen['ifVlan'] ?? null;
                $out['vlan'] = is_numeric($vlanVal) ? (int) $vlanVal : null;
            }
        }

        // 3. Fallback to ports_nac (by username, IP, or MAC)
        if ($out['device_id'] === null && Schema::hasTable('ports_nac')) {
            $nacQb = DB::table('ports_nac as n')
                ->join('devices as d', 'd.device_id', '=', 'n.device_id')
                ->join('ports as p', 'p.port_id', '=', 'n.port_id')
                ->select(['n.device_id', 'd.hostname', 'n.port_id', 'p.ifName', 'n.vlan', 'n.mac_address', 'n.ip_address'])
                ->where('n.historical', 0)
                ->where(static function ($w) use ($query, $cleanMac, $isMac): void {
                    $w->where('n.username', $query)->orWhere('n.ip_address', $query);
                    if ($isMac) {
                        $w->orWhereRaw('LOWER(REPLACE(REPLACE(REPLACE(n.mac_address, ":", ""), "-", ""), ".", "")) = ?', [$cleanMac]);
                    }
                });
            $this->scopeByDevice($nacQb, 'n.device_id');
            $nac = $nacQb->first();
            if ($nac !== null) {
                $out['device_id'] = (int) $nac->device_id;
                $out['hostname'] = (string) $nac->hostname;
                $out['port_id'] = (int) $nac->port_id;
                $out['ifName'] = (string) $nac->ifName;
                $out['vlan'] = is_numeric($nac->vlan) ? (int) $nac->vlan : null;
                $out['mac'] = $out['mac'] ?: (string) ($nac->mac_address ?? '');
                $out['ip'] = $out['ip'] ?: (string) ($nac->ip_address ?? '');
            }
        }

        return $out;
    }

    /**
     * 4.3: Site-scoped cached topology loader with outward expansion and explicit truncation warning.
     *
     * @return array{graph: array<int, array<int, array<string, mixed>>>, meta: array<string, mixed>}
     */
    private function loadTopologyWithExpansion(int $srcDevId, int $dstDevId, int $maxLinks = self::DEFAULT_LINK_LIMIT): array
    {
        $locIds = [];
        try {
            $rows = DB::table('devices')
                ->select(['device_id', 'location_id'])
                ->whereIn('device_id', array_values(array_unique([$srcDevId, $dstDevId])))
                ->get();
            foreach ($rows as $r) {
                if (! empty($r->location_id)) {
                    $locIds[] = (int) $r->location_id;
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }
        $locIds = array_values(array_unique($locIds));

        // 1. Try site-scoped topology first when source & destination have known site(s)
        if ($locIds !== []) {
            $siteTopo = $this->loadTopologyGraph($locIds, $maxLinks);
            if (self::shortestPathBfs($siteTopo['graph'], $srcDevId, $dstDevId, self::MAX_HOPS) !== []) {
                return $siteTopo;
            }
        }

        // 2. Expand outward to global topology only if site-scoped discovery did not connect both endpoints
        return $this->loadTopologyGraph([], $maxLinks);
    }

    /**
     * Loads active LLDP/CDP links (enriched with port oper_status, speed, and STP state)
     * into an undirected adjacency map, with per-site caching and explicit truncation metadata.
     *
     * @param array<int, int> $locationIds Empty = global scope
     * @return array{graph: array<int, array<int, array<string, mixed>>>, meta: array<string, mixed>}
     */
    private function loadTopologyGraph(array $locationIds = [], int $maxLinks = self::DEFAULT_LINK_LIMIT): array
    {
        $scope = $locationIds !== [] ? 'site' : 'global';
        $rbacKey = $this->allowedDeviceIds === null ? 'all' : md5(implode(',', $this->allowedDeviceIds));
        $cacheKey = $scope.':'.implode(',', $locationIds).':'.$rbacKey.':'.$maxLinks;

        if (isset(self::$topologyCache[$cacheKey]) && (time() - self::$topologyCache[$cacheKey]['loaded_at']) < 120) {
            return [
                'graph' => self::$topologyCache[$cacheKey]['graph'],
                'meta' => self::$topologyCache[$cacheKey]['meta'],
            ];
        }

        $siteDeviceIds = null;
        if ($locationIds !== []) {
            $siteDeviceIds = DB::table('devices')
                ->whereIn('location_id', $locationIds)
                ->pluck('device_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
            if ($siteDeviceIds === []) {
                return [
                    'graph' => [],
                    'meta' => ['scope' => $scope, 'location_ids' => $locationIds, 'edge_count' => 0, 'limit' => $maxLinks, 'truncated' => false, 'warning' => null],
                ];
            }
        }

        $qb = DB::table('links as l')
            ->leftJoin('ports as lp', 'lp.port_id', '=', 'l.local_port_id')
            ->select([
                'l.local_device_id', 'l.local_port_id', 'l.remote_device_id', 'l.remote_port_id', 'l.remote_port', 'l.protocol',
                'lp.ifName as local_ifName', 'lp.ifOperStatus as local_oper', 'lp.ifSpeed as local_speed',
                'lp.ifInErrors_delta as local_in_err', 'lp.ifOutErrors_delta as local_out_err',
            ])
            ->where('l.active', 1)
            ->whereNotNull('l.remote_device_id')
            ->where('l.remote_device_id', '>', 0);

        if ($siteDeviceIds !== null) {
            $qb->whereIn('l.local_device_id', $siteDeviceIds)->whereIn('l.remote_device_id', $siteDeviceIds);
        }
        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return [
                    'graph' => [],
                    'meta' => ['scope' => $scope, 'location_ids' => $locationIds, 'edge_count' => 0, 'limit' => $maxLinks, 'truncated' => false, 'warning' => null],
                ];
            }
            $qb->whereIn('l.local_device_id', $this->allowedDeviceIds)->whereIn('l.remote_device_id', $this->allowedDeviceIds);
        }

        // Fetch maxLinks + 1 to deterministically detect truncation
        $rows = $qb->limit($maxLinks + 1)->get()->all();
        $truncated = count($rows) > $maxLinks;
        if ($truncated) {
            $rows = array_slice($rows, 0, $maxLinks);
        }

        // Batch-load STP states for local ports so forwarding-aware path calculation avoids STP-blocked links
        $stpByPort = [];
        if (Schema::hasTable('ports_stp') && $rows !== []) {
            $portIds = array_values(array_unique(array_filter(array_map(
                static fn ($lk): int => (int) ($lk->local_port_id ?? 0),
                $rows
            ))));
            foreach (array_chunk($portIds, 500) as $chunk) {
                foreach (DB::table('ports_stp')->select(['port_id', 'state'])->whereIn('port_id', $chunk)->get() as $sr) {
                    $stpByPort[(int) $sr->port_id] = strtolower(trim((string) ($sr->state ?? '')));
                }
            }
        }

        $graph = [];
        foreach ($rows as $lk) {
            $u = (int) $lk->local_device_id;
            $v = (int) $lk->remote_device_id;
            if ($u <= 0 || $v <= 0 || $u === $v) {
                continue;
            }
            $lpid = (int) ($lk->local_port_id ?? 0);
            $rpid = (int) ($lk->remote_port_id ?? 0);
            $oper = strtolower((string) ($lk->local_oper ?? 'up'));
            $stpState = $stpByPort[$lpid] ?? '';
            $speed = (int) ($lk->local_speed ?? 0);
            $inErr = (int) ($lk->local_in_err ?? 0);
            $outErr = (int) ($lk->local_out_err ?? 0);

            $graph[$u][] = [
                'to' => $v,
                'local_port_id' => $lpid,
                'local_port' => (string) ($lk->local_ifName ?? ''),
                'remote_port_id' => $rpid,
                'remote_port' => (string) ($lk->remote_port ?? ''),
                'protocol' => (string) ($lk->protocol ?? 'lldp'),
                'oper_status' => $oper,
                'stp_state' => $stpState,
                'ifSpeed' => $speed,
                'in_errors_delta' => $inErr,
                'out_errors_delta' => $outErr,
            ];
            $graph[$v][] = [
                'to' => $u,
                'local_port_id' => $rpid,
                'local_port' => (string) ($lk->remote_port ?? ''),
                'remote_port_id' => $lpid,
                'remote_port' => (string) ($lk->local_ifName ?? ''),
                'protocol' => (string) ($lk->protocol ?? 'lldp'),
                'oper_status' => $oper,
                'stp_state' => $stpByPort[$rpid] ?? $stpState,
                'ifSpeed' => $speed,
                'in_errors_delta' => $inErr,
                'out_errors_delta' => $outErr,
            ];
        }

        $meta = [
            'scope' => $scope,
            'location_ids' => $locationIds,
            'edge_count' => count($rows),
            'limit' => $maxLinks,
            'truncated' => $truncated,
            'warning' => $truncated
                ? "Incomplete topology warning: {$scope} link discovery hit the {$maxLinks}-link safety cap; some alternate or cross-site paths may be omitted."
                : null,
        ];

        self::$topologyCache[$cacheKey] = ['graph' => $graph, 'meta' => $meta, 'loaded_at' => time()];

        return ['graph' => $graph, 'meta' => $meta];
    }

    /**
     * Collects all parallel edges between two devices.
     *
     * @param array<int, array<int, array<string, mixed>>> $graph
     * @return array<int, array<string, mixed>>
     */
    public static function collectEdgesBetween(array $graph, int $from, int $to): array
    {
        $out = [];
        foreach ($graph[$from] ?? [] as $edge) {
            if ((int) ($edge['to'] ?? 0) === $to) {
                $out[] = $edge;
            }
        }

        return $out;
    }

    /**
     * Selects the healthiest active forwarding edge among all parallel/LACP links between two devices (4.4).
     *
     * @param array<int, array<int, array<string, mixed>>> $graph
     * @return array<string, mixed>|null
     */
    public static function findBestEdge(array $graph, int $from, int $to): ?array
    {
        $edges = self::collectEdgesBetween($graph, $from, $to);
        if ($edges === []) {
            return null;
        }

        return self::evaluateParallelLinks($edges)['selected_edge'];
    }

    /**
     * Audits a single port for VLAN membership/tagging, LACP members, STP state,
     * errors/discards, SFP optical power, and optional Nautobot cable.
     *
     * @return array<string, mixed>|null
     */
    private function auditPort(int $deviceId, int $portId, ?int $vlan, bool $nautobotAvailable): ?array
    {
        $port = DB::table('ports')
            ->select([
                'port_id', 'ifIndex', 'ifName', 'ifDescr', 'ifAlias', 'ifOperStatus', 'ifAdminStatus',
                'ifSpeed', 'ifVlan', 'ifInErrors_delta', 'ifOutErrors_delta', 'ifInDiscards_delta', 'ifOutDiscards_delta',
            ])
            ->where('port_id', $portId)
            ->first();
        if ($port === null) {
            return null;
        }

        $issues = [];
        $ifName = (string) ($port->ifName ?: $port->ifDescr ?: ('port_'.$portId));

        if (($port->ifOperStatus ?? 'up') !== 'up') {
            $issues[] = ['severity' => 'critical', 'check' => 'port_status', 'detail' => "Port {$ifName} is {$port->ifOperStatus} (admin: {$port->ifAdminStatus})."];
        }

        // 1. Errors & discards
        $inErr = (int) ($port->ifInErrors_delta ?? 0);
        $outErr = (int) ($port->ifOutErrors_delta ?? 0);
        $inDisc = (int) ($port->ifInDiscards_delta ?? 0);
        $outDisc = (int) ($port->ifOutDiscards_delta ?? 0);
        if ($inErr > 0 || $outErr > 0) {
            $issues[] = ['severity' => 'warning', 'check' => 'interface_errors', 'detail' => "Increasing errors on {$ifName} (in_delta={$inErr}, out_delta={$outErr})."];
        }
        if ($inDisc > 0 || $outDisc > 0) {
            $issues[] = ['severity' => 'warning', 'check' => 'interface_discards', 'detail' => "Increasing discards on {$ifName} (in_delta={$inDisc}, out_delta={$outDisc})."];
        }

        // 2. VLAN membership & tagged/untagged state (tracks `polled` to distinguish `missing` vs `unknown`)
        $vlanState = null;
        if ($vlan !== null && Schema::hasTable('ports_vlans')) {
            $pv = DB::table('ports_vlans')->where('device_id', $deviceId)->where('port_id', $portId)->where('vlan', $vlan)->first();
            if ($pv !== null) {
                $vlanState = ['vlan' => $vlan, 'present' => true, 'polled' => true, 'mode' => ! empty($pv->untagged) ? 'untagged' : 'tagged', 'state' => (string) ($pv->state ?? '')];
            } elseif (is_numeric($port->ifVlan) && (int) $port->ifVlan === $vlan) {
                $vlanState = ['vlan' => $vlan, 'present' => true, 'polled' => true, 'mode' => 'untagged', 'state' => 'access'];
            } else {
                $hasAnyVlanRows = DB::table('ports_vlans')->where('device_id', $deviceId)->where('port_id', $portId)->exists()
                    || (is_numeric($port->ifVlan) && (int) $port->ifVlan > 0);
                $vlanState = ['vlan' => $vlan, 'present' => false, 'polled' => $hasAnyVlanRows, 'mode' => $hasAnyVlanRows ? 'missing' : 'unknown', 'state' => ''];
            }
        }

        // 3. STP state
        $stpState = null;
        if (Schema::hasTable('ports_stp')) {
            $stp = DB::table('ports_stp')->where('device_id', $deviceId)->where('port_id', $portId)->first();
            if ($stp !== null) {
                $st = strtolower(trim((string) ($stp->state ?? '')));
                $stpState = ['state' => $st, 'enable' => (string) ($stp->enable ?? ''), 'transitions' => (int) ($stp->forwardTransitions ?? 0)];
                if ($st !== '' && ! in_array($st, ['forwarding', 'disabled'], true)) {
                    $issues[] = ['severity' => 'critical', 'check' => 'stp_state', 'detail' => "STP state on {$ifName} is '{$st}' (not forwarding)."];
                }
            }
        }

        // 4. LACP / LAG members (ports_stack)
        $lacpMembers = [];
        if (Schema::hasTable('ports_stack') && ! empty($port->ifIndex)) {
            $stackRows = DB::table('ports_stack as ps')
                ->join('ports as mp', static function ($j) use ($deviceId): void {
                    $j->on('mp.ifIndex', '=', 'ps.low_ifIndex')->where('mp.device_id', '=', $deviceId);
                })
                ->select(['mp.port_id', 'mp.ifName', 'mp.ifOperStatus', 'mp.ifAdminStatus', 'mp.ifSpeed', 'mp.ifInErrors_delta'])
                ->where('ps.device_id', $deviceId)
                ->where('ps.high_ifIndex', (int) $port->ifIndex)
                ->where('ps.low_ifIndex', '>', 0)
                ->limit(16)
                ->get();
            foreach ($stackRows as $mr) {
                $lacpMembers[] = [
                    'ifName' => (string) $mr->ifName,
                    'oper' => (string) $mr->ifOperStatus,
                    'admin' => (string) $mr->ifAdminStatus,
                    'speed_bps' => (int) ($mr->ifSpeed ?? 0),
                    'in_errors_delta' => (int) ($mr->ifInErrors_delta ?? 0),
                ];
                if (($mr->ifOperStatus ?? 'up') !== 'up') {
                    $issues[] = ['severity' => 'warning', 'check' => 'lacp_member', 'detail' => "LAG member {$mr->ifName} under {$ifName} is {$mr->ifOperStatus}."];
                }
            }
        }

        // 5. SFP Optical Power (sensors dBm)
        $optics = [];
        $optRows = DB::table('sensors')
            ->select(['sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn', 'sensor_limit'])
            ->where('device_id', $deviceId)
            ->where('sensor_class', 'dbm')
            ->where('sensor_descr', 'like', '%'.$ifName.'%')
            ->limit(4)
            ->get();
        foreach ($optRows as $or) {
            $cur = is_numeric($or->sensor_current) ? (float) $or->sensor_current : null;
            $low = is_numeric($or->sensor_limit_low) ? (float) $or->sensor_limit_low : null;
            $lowWarn = is_numeric($or->sensor_limit_low_warn) ? (float) $or->sensor_limit_low_warn : null;
            $optics[] = ['descr' => (string) $or->sensor_descr, 'dbm' => $cur, 'low_limit' => $low];
            if ($cur !== null && (($low !== null && $cur <= $low) || ($lowWarn !== null && $cur <= $lowWarn) || $cur <= -14.0)) {
                $issues[] = ['severity' => 'warning', 'check' => 'sfp_optical_power', 'detail' => sprintf('Low optical power on %s (%s: %.2f dBm).', $ifName, $or->sensor_descr, $cur)];
            }
        }

        // 6. Optional Nautobot cable connection
        $nautobotCable = null;
        if ($nautobotAvailable && class_exists(Device::class) && class_exists(Port::class)) {
            try {
                $devModel = Device::query()->find($deviceId);
                $portModel = Port::query()->find($portId);
                if ($devModel !== null && $portModel !== null) {
                    $nbSvc = app()->make('LibreNMS\\Plugins\\Nautobot\\Services\\NautobotDataService');
                    $nbPort = $nbSvc->forPort($devModel, $portModel, false);
                    if (! empty($nbPort['cable'])) {
                        $nautobotCable = $nbPort['cable'];
                    }
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return [
            'port_id' => $portId,
            'ifName' => $ifName,
            'ifAlias' => (string) ($port->ifAlias ?? ''),
            'oper_status' => (string) ($port->ifOperStatus ?? ''),
            'speed_bps' => (int) ($port->ifSpeed ?? 0),
            'errors_delta' => ['in' => $inErr, 'out' => $outErr],
            'discards_delta' => ['in' => $inDisc, 'out' => $outDisc],
            'vlan_state' => $vlanState,
            'stp' => $stpState,
            'lacp_members' => $lacpMembers,
            'optics_dbm' => $optics,
            'nautobot_cable' => $nautobotCable,
            'issues' => $issues,
        ];
    }

    /** @return array<string, mixed>|null */
    private function lookupRouteForIp(int $deviceId, string $destIp): ?array
    {
        if (! Schema::hasTable('route') || filter_var($destIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }
        $rows = DB::table('route')
            ->select(['ipRouteDest', 'ipRouteMask', 'ipRouteNextHop', 'ipRouteProto', 'ipRouteMetric'])
            ->where('device_id', $deviceId)
            ->limit(2000)
            ->get()
            ->map(static fn ($r) => (array) $r)
            ->all();

        return self::matchLongestPrefix($destIp, $rows);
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

    private static function formatBps(int $bps): string
    {
        if ($bps >= 1_000_000_000) {
            return round($bps / 1_000_000_000, 1).' Gbps';
        }
        if ($bps >= 1_000_000) {
            return round($bps / 1_000_000, 1).' Mbps';
        }

        return $bps.' bps';
    }

    private static function escMermaid(string $s): string
    {
        return str_replace(['"', '<', '>'], ["'", '', ''], $s);
    }
}
