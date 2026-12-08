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
 * Deterministic LAN Forwarding-Path Calculation & Verification Engine.
 *
 * Combines LibreNMS ARP (`ipv4_mac`), FDB (`ports_fdb`), NAC (`ports_nac`),
 * LLDP/CDP topology (`links`), VLANs (`ports_vlans`), LACP/LAG (`ports_stack`),
 * STP (`ports_stp`), interface errors/discards (`ports`), optical DDM (`sensors`),
 * L3 routing (`route`), and optional Nautobot cables to deterministically compute
 * and verify the hop-by-hop path between two endpoints — never invented by the LLM.
 */
final class LanPathTracer
{
    private const MAX_HOPS = 10;

    /**
     * @param array<int, int>|null $allowedDeviceIds Null = full access, array = RBAC-scoped device IDs
     */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
        private readonly mixed $user = null,
    ) {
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

        $activeVlan = $vlanHint ?? ($src['vlan'] ?? ($dst['vlan'] ?? null));
        $isInterVlan = ($src['vlan'] !== null && $dst['vlan'] !== null && (int) $src['vlan'] !== (int) $dst['vlan']);

        // Build deterministic LLDP/CDP topology graph & compute shortest path (BFS)
        $graph = $this->loadTopologyGraph();
        $devicePath = self::shortestPathBfs($graph, (int) $src['device_id'], (int) $dst['device_id'], self::MAX_HOPS);

        if ($devicePath === []) {
            return [
                'source' => 'deterministic_lan_tracer',
                'path_found' => false,
                'reason' => sprintf(
                    'No active LLDP/CDP path found within %d hops between %s (device_id=%d) and %s (device_id=%d).',
                    self::MAX_HOPS,
                    $src['hostname'] ?? $source,
                    (int) $src['device_id'],
                    $dst['hostname'] ?? $destination,
                    (int) $dst['device_id']
                ),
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

            // Identify ingress port & egress port for this hop
            $ingressPortId = ($i === 0) ? ($src['port_id'] ?? null) : null;
            $egressPortId = ($i === $hopCount - 1) ? ($dst['port_id'] ?? null) : null;
            $linkToNext = null;

            if ($i > 0) {
                $prevId = $devicePath[$i - 1];
                $revEdge = self::findBestEdge($graph, $devId, $prevId);
                if ($revEdge !== null && ! empty($revEdge['local_port_id'])) {
                    $ingressPortId = (int) $revEdge['local_port_id'];
                }
            }
            if ($i < $hopCount - 1) {
                $nextId = $devicePath[$i + 1];
                $fwdEdge = self::findBestEdge($graph, $devId, $nextId);
                if ($fwdEdge !== null) {
                    $egressPortId = ! empty($fwdEdge['local_port_id']) ? (int) $fwdEdge['local_port_id'] : null;
                    $linkToNext = $fwdEdge;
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
                ] : null,
                'l3_route_to_dest' => $routeMatch,
                'flags' => array_values(array_unique($hopFlags)),
            ];
        }

        // Cross-link VLAN tagged/untagged consistency verification between consecutive hops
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
                'status' => $consistency['ok'] ? 'consistent' : 'mismatch',
                'detail' => $consistency['issue'] ?? 'Tagged/untagged VLAN membership consistent',
            ];
        }

        $mermaid = self::buildMermaidDiagram($src, $dst, $hops);

        return [
            'source' => 'deterministic_lan_tracer',
            'path_found' => true,
            'hop_count' => count($hops),
            'forwarding_mode' => $isInterVlan ? 'L3_inter_vlan' : 'L2_or_same_vlan',
            'active_vlan' => $activeVlan,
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
     * Pure deterministic BFS shortest-path over an adjacency list.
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
     * Deterministic check for tagged/untagged VLAN consistency across an inter-switch link.
     *
     * @param array<string, mixed>|null $sideA
     * @param array<string, mixed>|null $sideB
     * @return array{ok: bool, severity: string, issue: ?string}
     */
    public static function verifyLinkVlanConsistency(?array $sideA, ?array $sideB, ?int $vlan): array
    {
        if ($vlan === null || $sideA === null || $sideB === null) {
            return ['ok' => true, 'severity' => 'info', 'issue' => null];
        }
        $aHas = ! empty($sideA['present']);
        $bHas = ! empty($sideB['present']);
        if (! $aHas && ! $bHas) {
            return ['ok' => true, 'severity' => 'info', 'issue' => null];
        }
        if ($aHas !== $bHas) {
            return [
                'ok' => false,
                'severity' => 'critical',
                'issue' => "VLAN {$vlan} is present on one end of the link but missing on the peer end.",
            ];
        }
        $aMode = (string) ($sideA['mode'] ?? 'unknown');
        $bMode = (string) ($sideB['mode'] ?? 'unknown');
        if ($aMode !== 'unknown' && $bMode !== 'unknown' && $aMode !== $bMode) {
            return [
                'ok' => false,
                'severity' => 'critical',
                'issue' => "VLAN {$vlan} tagging mismatch across link ({$aMode} vs {$bMode}).",
            ];
        }

        return ['ok' => true, 'severity' => 'info', 'issue' => null];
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
    public static function buildMermaidDiagram(array $src, array $dst, array $hops): string
    {
        $lines = ['flowchart TD'];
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
     * Loads active LLDP/CDP links into an undirected adjacency map.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function loadTopologyGraph(): array
    {
        $qb = DB::table('links')
            ->select(['local_device_id', 'local_port_id', 'remote_device_id', 'remote_port_id', 'remote_port', 'protocol'])
            ->where('active', 1)
            ->whereNotNull('remote_device_id')
            ->where('remote_device_id', '>', 0);
        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return [];
            }
            $qb->whereIn('local_device_id', $this->allowedDeviceIds)->whereIn('remote_device_id', $this->allowedDeviceIds);
        }

        $graph = [];
        foreach ($qb->limit(15000)->get() as $lk) {
            $u = (int) $lk->local_device_id;
            $v = (int) $lk->remote_device_id;
            if ($u <= 0 || $v <= 0 || $u === $v) {
                continue;
            }
            $graph[$u][] = [
                'to' => $v,
                'local_port_id' => (int) ($lk->local_port_id ?? 0),
                'remote_port_id' => (int) ($lk->remote_port_id ?? 0),
                'remote_port' => (string) ($lk->remote_port ?? ''),
                'protocol' => (string) ($lk->protocol ?? 'lldp'),
            ];
            $graph[$v][] = [
                'to' => $u,
                'local_port_id' => (int) ($lk->remote_port_id ?? 0),
                'remote_port_id' => (int) ($lk->local_port_id ?? 0),
                'remote_port' => '',
                'protocol' => (string) ($lk->protocol ?? 'lldp'),
            ];
        }

        return $graph;
    }

    /**
     * @param array<int, array<int, array<string, mixed>>> $graph
     * @return array<string, mixed>|null
     */
    private static function findBestEdge(array $graph, int $from, int $to): ?array
    {
        foreach ($graph[$from] ?? [] as $edge) {
            if ((int) ($edge['to'] ?? 0) === $to) {
                return $edge;
            }
        }

        return null;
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

        // 2. VLAN membership & tagged/untagged state
        $vlanState = null;
        if ($vlan !== null && Schema::hasTable('ports_vlans')) {
            $pv = DB::table('ports_vlans')->where('device_id', $deviceId)->where('port_id', $portId)->where('vlan', $vlan)->first();
            if ($pv !== null) {
                $vlanState = ['vlan' => $vlan, 'present' => true, 'mode' => ! empty($pv->untagged) ? 'untagged' : 'tagged', 'state' => (string) ($pv->state ?? '')];
            } elseif (is_numeric($port->ifVlan) && (int) $port->ifVlan === $vlan) {
                $vlanState = ['vlan' => $vlan, 'present' => true, 'mode' => 'untagged', 'state' => 'access'];
            } else {
                $vlanState = ['vlan' => $vlan, 'present' => false, 'mode' => 'missing', 'state' => ''];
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
                ->select(['mp.port_id', 'mp.ifName', 'mp.ifOperStatus', 'mp.ifAdminStatus', 'mp.ifInErrors_delta'])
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

    private static function escMermaid(string $s): string
    {
        return str_replace(['"', '<', '>'], ["'", '', ''], $s);
    }
}
