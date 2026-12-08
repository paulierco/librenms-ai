<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\ApiClients\Oxidized;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Deterministic Pre-Change & Post-Change Validation Engine with Semaphore Integration (v2.11.0).
 *
 * Captures persistent JSON baselines before a Semaphore/Ansible network change across all 8 domains:
 *   1. Port status (oper/admin, speed, error/discard counters)
 *   2. VLANs and LACP (ports_vlans, vlans, ports_stack LAG members)
 *   3. OSPF & BGP neighbors
 *   4. NAC sessions (ports_nac)
 *   5. Device availability (status, uptime, OS version, active alerts)
 *   6. CPU and memory (processors, mempools)
 *   7. LLDP/CDP topology (links)
 *   8. Configuration (Oxidized running config SHA-256 hash & line count)
 *
 * Afterward, deterministically diffs pre vs post (auto-capturing post if omitted), correlates the
 * linked Semaphore task status/output, and reports exact regressions with a PASS / WARNING / FAIL verdict.
 */
final class ChangeValidationService
{
    private const MAX_SNAPSHOTS = 100;

    private readonly string $snapshotDir;

    /** @param array<int, int>|null $allowedDeviceIds */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
        ?string $snapshotDir = null,
    ) {
        if ($snapshotDir !== null && $snapshotDir !== '') {
            $this->snapshotDir = rtrim($snapshotDir, '/');
        } elseif (function_exists('storage_path')) {
            $this->snapshotDir = storage_path('app/librenms-ai/change_snapshots');
        } else {
            $this->snapshotDir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-change-snapshots';
        }
    }

    /**
     * Captures and persists a pre-change or post-change state snapshot for the targeted devices.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function capture(array $args): array
    {
        $phase = in_array(strtolower((string) ($args['phase'] ?? 'pre')), ['pre', 'post'], true)
            ? strtolower((string) ($args['phase'] ?? 'pre'))
            : 'pre';
        $label = trim((string) ($args['change_label'] ?? ''));
        $semProjectId = isset($args['semaphore_project_id']) && is_numeric($args['semaphore_project_id'])
            ? (int) $args['semaphore_project_id']
            : null;
        $semTaskId = isset($args['semaphore_task_id']) && is_numeric($args['semaphore_task_id'])
            ? (int) $args['semaphore_task_id']
            : null;
        $semTemplate = trim((string) ($args['semaphore_template'] ?? ''));

        $devices = $this->resolveTargetDevices($args);
        if ($devices === []) {
            throw new RuntimeException('No authorized devices matched for change snapshot. Provide device_id, device_ids, or hostname_contains.');
        }

        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);
        $capturedDevices = $this->collectStateForDevices($devices);

        $semaphoreMeta = $this->fetchSemaphoreTaskMeta($semTaskId, $semProjectId, $semTemplate);
        $snapshotId = 'chg_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(4));

        $snapshot = [
            'snapshot_id' => $snapshotId,
            'phase' => $phase,
            'change_label' => $label !== '' ? $label : ($semaphoreMeta['template_name'] ?? 'Network Change'),
            'captured_at' => gmdate('c'),
            'device_ids' => $devIds,
            'device_count' => count($devIds),
            'semaphore' => $semaphoreMeta,
            'devices' => $capturedDevices,
        ];

        $this->saveSnapshot($snapshot);

        return [
            'source' => 'native_db',
            'snapshot_id' => $snapshotId,
            'phase' => $phase,
            'change_label' => $snapshot['change_label'],
            'captured_at' => $snapshot['captured_at'],
            'device_count' => count($devIds),
            'semaphore' => $semaphoreMeta,
            'summary' => self::summarizeSnapshot($snapshot),
            'next_step' => "Run your Semaphore playbook, then call change_snapshot_compare(pre_snapshot_id=\"{$snapshotId}\") to automatically capture post-change state and detect regressions.",
        ];
    }

    /**
     * Compares a pre-change snapshot against a post-change snapshot (auto-capturing
     * a live post-change snapshot of the exact same devices if post_snapshot_id is omitted).
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function compare(array $args): array
    {
        $preId = trim((string) ($args['pre_snapshot_id'] ?? ''));
        if ($preId === '') {
            throw new RuntimeException('change_snapshot_compare requires pre_snapshot_id.');
        }
        $pre = $this->loadSnapshot($preId);
        if ($pre === null) {
            throw new RuntimeException("Pre-change snapshot '{$preId}' not found.");
        }
        $this->assertSnapshotAuthorized($pre);

        $postId = trim((string) ($args['post_snapshot_id'] ?? ''));
        if ($postId !== '') {
            $post = $this->loadSnapshot($postId);
            if ($post === null) {
                throw new RuntimeException("Post-change snapshot '{$postId}' not found.");
            }
            $this->assertSnapshotAuthorized($post);
        } else {
            // Auto-capture live post-change state for the exact same device_ids
            $semTaskId = isset($args['semaphore_task_id']) && is_numeric($args['semaphore_task_id'])
                ? (int) $args['semaphore_task_id']
                : ($pre['semaphore']['task_id'] ?? null);
            $semProjectId = isset($args['semaphore_project_id']) && is_numeric($args['semaphore_project_id'])
                ? (int) $args['semaphore_project_id']
                : ($pre['semaphore']['project_id'] ?? null);

            $captured = $this->capture([
                'phase' => 'post',
                'device_ids' => (array) ($pre['device_ids'] ?? []),
                'change_label' => (string) ($pre['change_label'] ?? 'Post-Change'),
                'semaphore_task_id' => $semTaskId,
                'semaphore_project_id' => $semProjectId,
                'semaphore_template' => (string) ($pre['semaphore']['template_name'] ?? ''),
            ]);
            $postId = (string) $captured['snapshot_id'];
            $post = $this->loadSnapshot($postId);
            if ($post === null) {
                throw new RuntimeException('Failed to reload auto-captured post-change snapshot.');
            }
        }

        // Refresh live Semaphore task status/output tail if a task_id is linked
        $semTaskId = isset($args['semaphore_task_id']) && is_numeric($args['semaphore_task_id'])
            ? (int) $args['semaphore_task_id']
            : ($post['semaphore']['task_id'] ?? ($pre['semaphore']['task_id'] ?? null));
        $semProjectId = isset($args['semaphore_project_id']) && is_numeric($args['semaphore_project_id'])
            ? (int) $args['semaphore_project_id']
            : ($post['semaphore']['project_id'] ?? ($pre['semaphore']['project_id'] ?? null));
        $semaphoreStatus = $this->fetchSemaphoreTaskMeta(
            is_numeric($semTaskId) ? (int) $semTaskId : null,
            is_numeric($semProjectId) ? (int) $semProjectId : null,
            (string) ($pre['semaphore']['template_name'] ?? ''),
            true
        );

        $diff = self::diffSnapshots($pre, $post);
        $diff['source'] = 'native_db';
        $diff['semaphore'] = $semaphoreStatus;

        return $diff;
    }

    /**
     * Lists recent saved pre/post change snapshots accessible to the current user.
     *
     * @return array<string, mixed>
     */
    public function listSnapshots(int $limit = 20): array
    {
        $limit = max(1, min(50, $limit));
        if (! is_dir($this->snapshotDir)) {
            return ['source' => 'native_db', 'count' => 0, 'snapshots' => []];
        }

        $files = glob($this->snapshotDir.'/chg_*.json') ?: [];
        rsort($files); // newest first (timestamp-prefixed IDs)

        $out = [];
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if (! is_string($raw)) {
                continue;
            }
            $data = json_decode($raw, true);
            if (! is_array($data) || empty($data['snapshot_id'])) {
                continue;
            }
            if (! $this->isSnapshotAuthorized($data)) {
                continue;
            }
            $out[] = [
                'snapshot_id' => (string) $data['snapshot_id'],
                'phase' => (string) ($data['phase'] ?? 'pre'),
                'change_label' => (string) ($data['change_label'] ?? ''),
                'captured_at' => (string) ($data['captured_at'] ?? ''),
                'device_count' => (int) ($data['device_count'] ?? 0),
                'device_ids' => (array) ($data['device_ids'] ?? []),
                'semaphore_task_id' => $data['semaphore']['task_id'] ?? null,
                'semaphore_template' => $data['semaphore']['template_name'] ?? null,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }

        return [
            'source' => 'native_db',
            'count' => count($out),
            'snapshots' => $out,
        ];
    }

    /**
     * Pure-PHP deterministic pre-change vs post-change diff engine across all 8 domains.
     *
     * @param array<string, mixed> $pre
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    public static function diffSnapshots(array $pre, array $post): array
    {
        $preDevs = (array) ($pre['devices'] ?? []);
        $postDevs = (array) ($post['devices'] ?? []);

        $regressions = [
            'availability' => [],
            'ports' => [],
            'vlans_and_lacp' => [],
            'routing_neighbors' => [],
            'nac_sessions' => [],
            'cpu_memory' => [],
            'lldp_topology' => [],
            'configuration' => [],
        ];

        $criticalCount = 0;
        $warningCount = 0;
        $changedConfigs = 0;

        foreach ($preDevs as $devKey => $preD) {
            if (! is_array($preD)) {
                continue;
            }
            $hostname = (string) ($preD['hostname'] ?? ('device#'.$devKey));
            $postD = isset($postDevs[$devKey]) && is_array($postDevs[$devKey]) ? $postDevs[$devKey] : null;

            if ($postD === null) {
                $regressions['availability'][] = [
                    'severity' => 'critical',
                    'hostname' => $hostname,
                    'issue' => 'Device missing from post-change snapshot',
                ];
                $criticalCount++;
                continue;
            }

            // 1. Device availability, uptime (reboots), OS version & active alerts
            $preAv = (array) ($preD['availability'] ?? []);
            $postAv = (array) ($postD['availability'] ?? []);
            if ((int) ($preAv['status'] ?? 1) === 1 && (int) ($postAv['status'] ?? 0) === 0) {
                $regressions['availability'][] = [
                    'severity' => 'critical',
                    'hostname' => $hostname,
                    'issue' => 'Device went DOWN after change',
                ];
                $criticalCount++;
            }
            if (isset($preAv['uptime'], $postAv['uptime']) && (int) $preAv['uptime'] > 300 && (int) $postAv['uptime'] < (int) $preAv['uptime']) {
                $regressions['availability'][] = [
                    'severity' => 'warning',
                    'hostname' => $hostname,
                    'issue' => sprintf('Device rebooted during change (uptime %ds -> %ds)', (int) $preAv['uptime'], (int) $postAv['uptime']),
                ];
                $warningCount++;
            }
            $preAlertRules = array_column((array) ($preAv['active_alerts'] ?? []), 'rule');
            foreach ((array) ($postAv['active_alerts'] ?? []) as $al) {
                $rule = (string) ($al['rule'] ?? 'Alert');
                if (! in_array($rule, $preAlertRules, true)) {
                    $sev = strtolower((string) ($al['severity'] ?? 'warning')) === 'critical' ? 'critical' : 'warning';
                    $regressions['availability'][] = [
                        'severity' => $sev,
                        'hostname' => $hostname,
                        'issue' => "New active alert triggered: {$rule}",
                    ];
                    if ($sev === 'critical') {
                        $criticalCount++;
                    } else {
                        $warningCount++;
                    }
                }
            }

            // 2. Port status, speed downgrades, and error/discard counter increases
            $prePorts = self::indexByKey((array) ($preD['ports'] ?? []), 'ifName');
            $postPorts = self::indexByKey((array) ($postD['ports'] ?? []), 'ifName');
            foreach ($prePorts as $ifName => $pp) {
                $np = $postPorts[$ifName] ?? null;
                if ($np === null) {
                    $regressions['ports'][] = [
                        'severity' => 'warning',
                        'hostname' => $hostname,
                        'port' => $ifName,
                        'issue' => 'Port disappeared from inventory',
                    ];
                    $warningCount++;
                    continue;
                }
                if (strtolower((string) ($pp['ifOperStatus'] ?? '')) === 'up' && strtolower((string) ($np['ifOperStatus'] ?? '')) !== 'up') {
                    $regressions['ports'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'port' => $ifName,
                        'issue' => 'Port went DOWN (up -> '.(string) ($np['ifOperStatus'] ?? 'down').')',
                    ];
                    $criticalCount++;
                }
                $preSpd = (int) ($pp['ifSpeed'] ?? 0);
                $postSpd = (int) ($np['ifSpeed'] ?? 0);
                if ($preSpd > 0 && $postSpd > 0 && $postSpd < $preSpd && strtolower((string) ($np['ifOperStatus'] ?? '')) === 'up') {
                    $regressions['ports'][] = [
                        'severity' => 'warning',
                        'hostname' => $hostname,
                        'port' => $ifName,
                        'issue' => sprintf('Link speed downgraded (%d Mbps -> %d Mbps)', (int) ($preSpd / 1_000_000), (int) ($postSpd / 1_000_000)),
                    ];
                    $warningCount++;
                }
                $inErrDelta = max(0, (int) ($np['ifInErrors'] ?? 0) - (int) ($pp['ifInErrors'] ?? 0));
                $outErrDelta = max(0, (int) ($np['ifOutErrors'] ?? 0) - (int) ($pp['ifOutErrors'] ?? 0));
                if ($inErrDelta >= 10 || $outErrDelta >= 10) {
                    $regressions['ports'][] = [
                        'severity' => 'warning',
                        'hostname' => $hostname,
                        'port' => $ifName,
                        'issue' => "Post-change interface errors increased (+{$inErrDelta} in / +{$outErrDelta} out)",
                    ];
                    $warningCount++;
                }
            }

            // 3. VLANs and LACP members
            $preVlans = (array) (($preD['vlans_and_lacp'] ?? [])['vlans'] ?? []);
            $postVlans = (array) (($postD['vlans_and_lacp'] ?? [])['vlans'] ?? []);
            $missingVlans = array_values(array_diff($preVlans, $postVlans));
            if ($missingVlans !== []) {
                $regressions['vlans_and_lacp'][] = [
                    'severity' => 'critical',
                    'hostname' => $hostname,
                    'issue' => 'VLANs missing after change: '.implode(', ', array_slice($missingVlans, 0, 15)),
                ];
                $criticalCount++;
            }

            $preLacp = self::indexByKey((array) (($preD['vlans_and_lacp'] ?? [])['lacp_members'] ?? []), 'key');
            $postLacp = self::indexByKey((array) (($postD['vlans_and_lacp'] ?? [])['lacp_members'] ?? []), 'key');
            foreach ($preLacp as $lKey => $lm) {
                $nlm = $postLacp[$lKey] ?? null;
                if ($nlm === null) {
                    $regressions['vlans_and_lacp'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'issue' => "LACP member dropped from LAG: {$lKey}",
                    ];
                    $criticalCount++;
                } elseif (strtolower((string) ($lm['oper_status'] ?? '')) === 'up' && strtolower((string) ($nlm['oper_status'] ?? '')) !== 'up') {
                    $regressions['vlans_and_lacp'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'issue' => "LACP member went down: {$lKey}",
                    ];
                    $criticalCount++;
                }
            }

            // 4. OSPF and BGP neighbors
            $preBgp = self::indexByKey((array) (($preD['routing_neighbors'] ?? [])['bgp_peers'] ?? []), 'peer');
            $postBgp = self::indexByKey((array) (($postD['routing_neighbors'] ?? [])['bgp_peers'] ?? []), 'peer');
            foreach ($preBgp as $peerIp => $bp) {
                if (strtolower((string) ($bp['state'] ?? '')) !== 'established') {
                    continue;
                }
                $nbp = $postBgp[$peerIp] ?? null;
                if ($nbp === null || strtolower((string) ($nbp['state'] ?? '')) !== 'established') {
                    $regressions['routing_neighbors'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'protocol' => 'BGP',
                        'peer' => $peerIp,
                        'issue' => 'BGP peer lost Established state (now '.($nbp !== null ? (string) ($nbp['state'] ?? 'unknown') : 'missing').')',
                    ];
                    $criticalCount++;
                }
            }

            $preOspf = self::indexByKey((array) (($preD['routing_neighbors'] ?? [])['ospf_neighbors'] ?? []), 'neighbor');
            $postOspf = self::indexByKey((array) (($postD['routing_neighbors'] ?? [])['ospf_neighbors'] ?? []), 'neighbor');
            foreach ($preOspf as $nbrIp => $on) {
                if (strtolower((string) ($on['state'] ?? '')) !== 'full') {
                    continue;
                }
                $non = $postOspf[$nbrIp] ?? null;
                if ($non === null || strtolower((string) ($non['state'] ?? '')) !== 'full') {
                    $regressions['routing_neighbors'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'protocol' => 'OSPF',
                        'peer' => $nbrIp,
                        'issue' => 'OSPF neighbor lost Full adjacency (now '.($non !== null ? (string) ($non['state'] ?? 'unknown') : 'missing').')',
                    ];
                    $criticalCount++;
                }
            }

            // 5. NAC sessions
            $preNac = (array) ($preD['nac_sessions'] ?? []);
            $postNac = (array) ($postD['nac_sessions'] ?? []);
            $preAuthCount = (int) ($preNac['authenticated_count'] ?? 0);
            $postAuthCount = (int) ($postNac['authenticated_count'] ?? 0);
            if ($preAuthCount > 0 && $postAuthCount < $preAuthCount) {
                $lost = $preAuthCount - $postAuthCount;
                $sev = ($lost >= 5 || ($preAuthCount >= 4 && $postAuthCount === 0)) ? 'critical' : 'warning';
                $regressions['nac_sessions'][] = [
                    'severity' => $sev,
                    'hostname' => $hostname,
                    'issue' => "Authenticated NAC sessions dropped ({$preAuthCount} -> {$postAuthCount}, -{$lost} sessions)",
                ];
                if ($sev === 'critical') {
                    $criticalCount++;
                } else {
                    $warningCount++;
                }
            }
            $preFailCount = (int) ($preNac['failed_count'] ?? 0);
            $postFailCount = (int) ($postNac['failed_count'] ?? 0);
            if ($postFailCount > $preFailCount) {
                $regressions['nac_sessions'][] = [
                    'severity' => 'warning',
                    'hostname' => $hostname,
                    'issue' => "Failed NAC authentications increased ({$preFailCount} -> {$postFailCount})",
                ];
                $warningCount++;
            }

            // 6. CPU and memory
            $preCm = (array) ($preD['cpu_memory'] ?? []);
            $postCm = (array) ($postD['cpu_memory'] ?? []);
            if (isset($preCm['cpu_max_pct'], $postCm['cpu_max_pct'])) {
                $cpuDelta = round((float) $postCm['cpu_max_pct'] - (float) $preCm['cpu_max_pct'], 1);
                if ($cpuDelta >= 20.0 || ((float) $postCm['cpu_max_pct'] >= 85.0 && $cpuDelta >= 5.0)) {
                    $regressions['cpu_memory'][] = [
                        'severity' => (float) $postCm['cpu_max_pct'] >= 90.0 ? 'critical' : 'warning',
                        'hostname' => $hostname,
                        'issue' => sprintf('CPU spike after change (%.1f%% -> %.1f%%, +%.1f%%)', (float) $preCm['cpu_max_pct'], (float) $postCm['cpu_max_pct'], $cpuDelta),
                    ];
                    if ((float) $postCm['cpu_max_pct'] >= 90.0) {
                        $criticalCount++;
                    } else {
                        $warningCount++;
                    }
                }
            }
            if (isset($preCm['mem_max_pct'], $postCm['mem_max_pct'])) {
                $memDelta = round((float) $postCm['mem_max_pct'] - (float) $preCm['mem_max_pct'], 1);
                if ($memDelta >= 15.0 || ((float) $postCm['mem_max_pct'] >= 85.0 && $memDelta >= 5.0)) {
                    $regressions['cpu_memory'][] = [
                        'severity' => (float) $postCm['mem_max_pct'] >= 92.0 ? 'critical' : 'warning',
                        'hostname' => $hostname,
                        'issue' => sprintf('Memory usage jumped after change (%.1f%% -> %.1f%%, +%.1f%%)', (float) $preCm['mem_max_pct'], (float) $postCm['mem_max_pct'], $memDelta),
                    ];
                    if ((float) $postCm['mem_max_pct'] >= 92.0) {
                        $criticalCount++;
                    } else {
                        $warningCount++;
                    }
                }
            }

            // 7. LLDP/CDP topology
            $preLinks = self::indexByKey((array) ($preD['lldp_topology'] ?? []), 'key');
            $postLinks = self::indexByKey((array) ($postD['lldp_topology'] ?? []), 'key');
            foreach ($preLinks as $lnkKey => $lnk) {
                if (! isset($postLinks[$lnkKey])) {
                    $regressions['lldp_topology'][] = [
                        'severity' => 'critical',
                        'hostname' => $hostname,
                        'issue' => "Lost LLDP/CDP neighbor: {$lnkKey}",
                    ];
                    $criticalCount++;
                }
            }

            // 8. Configuration hash diff
            $preCfg = (array) ($preD['configuration'] ?? []);
            $postCfg = (array) ($postD['configuration'] ?? []);
            $preHash = (string) ($preCfg['sha256'] ?? '');
            $postHash = (string) ($postCfg['sha256'] ?? '');
            if ($preHash !== '' && $postHash !== '' && $preHash !== $postHash) {
                $changedConfigs++;
                $lineDelta = (int) ($postCfg['line_count'] ?? 0) - (int) ($preCfg['line_count'] ?? 0);
                $regressions['configuration'][] = [
                    'severity' => 'info',
                    'hostname' => $hostname,
                    'changed' => true,
                    'line_delta' => $lineDelta,
                    'issue' => sprintf('Oxidized running config changed (%+d lines; call oxidized_diff for exact line diff)', $lineDelta),
                ];
            }
        }

        $verdict = $criticalCount > 0 ? 'FAIL' : ($warningCount > 0 ? 'WARNING' : 'PASS');

        return [
            'verdict' => $verdict,
            'change_label' => (string) ($pre['change_label'] ?? ''),
            'pre_snapshot_id' => (string) ($pre['snapshot_id'] ?? ''),
            'pre_captured_at' => (string) ($pre['captured_at'] ?? ''),
            'post_snapshot_id' => (string) ($post['snapshot_id'] ?? ''),
            'post_captured_at' => (string) ($post['captured_at'] ?? ''),
            'devices_compared' => count($preDevs),
            'summary' => [
                'critical_regressions' => $criticalCount,
                'warnings' => $warningCount,
                'configs_changed' => $changedConfigs,
                'domain_counts' => [
                    'availability' => count($regressions['availability']),
                    'ports' => count($regressions['ports']),
                    'vlans_and_lacp' => count($regressions['vlans_and_lacp']),
                    'routing_neighbors' => count($regressions['routing_neighbors']),
                    'nac_sessions' => count($regressions['nac_sessions']),
                    'cpu_memory' => count($regressions['cpu_memory']),
                    'lldp_topology' => count($regressions['lldp_topology']),
                    'configuration' => count($regressions['configuration']),
                ],
            ],
            'regressions' => $regressions,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<int, array<string, mixed>>
     */
    private function resolveTargetDevices(array $args): array
    {
        $qb = DB::table('devices')
            ->select(['device_id', 'hostname', 'sysName', 'os', 'version', 'hardware', 'status', 'uptime'])
            ->where('disabled', 0);

        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return [];
            }
            $qb->whereIn('device_id', $this->allowedDeviceIds);
        }

        if (! empty($args['device_ids']) && is_array($args['device_ids'])) {
            $ids = array_values(array_filter(array_map('intval', $args['device_ids']), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $qb->whereIn('device_id', array_slice($ids, 0, 50));
        } elseif (! empty($args['device_id'])) {
            $qb->where('device_id', (int) $args['device_id']);
        } elseif (! empty($args['hostname_contains'])) {
            $qb->where('hostname', 'like', '%'.trim((string) $args['hostname_contains']).'%');
        } else {
            return [];
        }

        return $qb->limit(50)->get()->map(static fn ($r) => (array) $r)->all();
    }

    /**
     * Collects all 8 state domains for the given devices.
     *
     * @param array<int, array<string, mixed>> $devices
     * @return array<string, array<string, mixed>>
     */
    private function collectStateForDevices(array $devices): array
    {
        $devIds = array_map(static fn (array $d): int => (int) $d['device_id'], $devices);
        $out = [];

        // Batch-fetch all 7 DB tables in minimal queries
        $portsByDev = [];
        $portByIfIndex = [];
        $portById = [];
        $hasDiscards = EnterpriseDbGuard::hasColumn('ports', 'ifInDiscards')
            && EnterpriseDbGuard::hasColumn('ports', 'ifOutDiscards');
        $portCols = [
            'port_id', 'device_id', 'ifIndex', 'ifName', 'ifDescr',
            'ifAdminStatus', 'ifOperStatus', 'ifSpeed',
            'ifInErrors', 'ifOutErrors',
        ];
        if ($hasDiscards) {
            $portCols[] = 'ifInDiscards';
            $portCols[] = 'ifOutDiscards';
        }
        $portRows = DB::table('ports')
            ->select($portCols)
            ->whereIn('device_id', $devIds)
            ->where('deleted', 0)
            ->get();
        foreach ($portRows as $p) {
            $dId = (int) $p->device_id;
            $ifName = (string) ($p->ifName ?: $p->ifDescr ?: ('ifIndex-'.$p->ifIndex));
            $row = [
                'port_id' => (int) $p->port_id,
                'ifIndex' => (int) $p->ifIndex,
                'ifName' => $ifName,
                'ifAdminStatus' => (string) ($p->ifAdminStatus ?? ''),
                'ifOperStatus' => (string) ($p->ifOperStatus ?? ''),
                'ifSpeed' => (int) ($p->ifSpeed ?? 0),
                'ifInErrors' => (int) ($p->ifInErrors ?? 0),
                'ifOutErrors' => (int) ($p->ifOutErrors ?? 0),
                'ifInDiscards' => (int) ($p->ifInDiscards ?? 0),
                'ifOutDiscards' => (int) ($p->ifOutDiscards ?? 0),
            ];
            $portsByDev[$dId][] = $row;
            $portByIfIndex[$dId][(int) $p->ifIndex] = $row;
            $portById[(int) $p->port_id] = $row;
        }

        // VLANs
        $vlansByDev = [];
        if (Schema::hasTable('vlans')) {
            foreach (DB::table('vlans')->select(['device_id', 'vlan_vlan'])->whereIn('device_id', $devIds)->get() as $v) {
                $vlansByDev[(int) $v->device_id][] = (int) $v->vlan_vlan;
            }
        }

        // LACP / ports_stack
        $lacpByDev = [];
        if (Schema::hasTable('ports_stack')) {
            foreach (DB::table('ports_stack')->select(['device_id', 'port_id_high', 'port_id_low', 'ifStackStatus'])->whereIn('device_id', $devIds)->where('port_id_high', '>', 0)->where('port_id_low', '>', 0)->get() as $st) {
                $dId = (int) $st->device_id;
                $highPort = $portByIfIndex[$dId][(int) $st->port_id_high]['ifName'] ?? ('if#'.$st->port_id_high);
                $lowRow = $portByIfIndex[$dId][(int) $st->port_id_low] ?? null;
                $lowPort = $lowRow !== null ? $lowRow['ifName'] : ('if#'.$st->port_id_low);
                $lacpByDev[$dId][] = [
                    'key' => "{$highPort}->{$lowPort}",
                    'lag' => $highPort,
                    'member' => $lowPort,
                    'oper_status' => $lowRow !== null ? $lowRow['ifOperStatus'] : 'unknown',
                ];
            }
        }

        // BGP peers
        $bgpByDev = [];
        if (Schema::hasTable('bgpPeers')) {
            foreach (DB::table('bgpPeers')->select(['device_id', 'bgpPeerIdentifier', 'bgpPeerState', 'bgpPeerAdminStatus', 'bgpPeerRemoteAs'])->whereIn('device_id', $devIds)->get() as $b) {
                $bgpByDev[(int) $b->device_id][] = [
                    'peer' => (string) $b->bgpPeerIdentifier,
                    'state' => (string) ($b->bgpPeerState ?? ''),
                    'admin_status' => (string) ($b->bgpPeerAdminStatus ?? ''),
                    'remote_as' => (int) ($b->bgpPeerRemoteAs ?? 0),
                ];
            }
        }

        // OSPF neighbors
        $ospfByDev = [];
        if (Schema::hasTable('ospf_nbrs')) {
            foreach (DB::table('ospf_nbrs')->select(['device_id', 'ospfNbrIpAddr', 'ospfNbrRtrId', 'ospfNbrState'])->whereIn('device_id', $devIds)->get() as $o) {
                $ospfByDev[(int) $o->device_id][] = [
                    'neighbor' => (string) $o->ospfNbrIpAddr,
                    'router_id' => (string) ($o->ospfNbrRtrId ?? ''),
                    'state' => (string) ($o->ospfNbrState ?? ''),
                ];
            }
        }

        // NAC sessions
        $nacByDev = [];
        if (Schema::hasTable('ports_nac')) {
            foreach (DB::table('ports_nac')->select(['device_id', 'authc_status', 'authz_status', 'vlan'])->whereIn('device_id', $devIds)->get() as $n) {
                $dId = (int) $n->device_id;
                if (! isset($nacByDev[$dId])) {
                    $nacByDev[$dId] = ['total' => 0, 'authenticated_count' => 0, 'failed_count' => 0];
                }
                $nacByDev[$dId]['total']++;
                $ac = strtolower((string) ($n->authc_status ?? ''));
                $az = strtolower((string) ($n->authz_status ?? ''));
                if (str_contains($ac, 'fail') || str_contains($az, 'unauth') || str_contains($ac, 'reject')) {
                    $nacByDev[$dId]['failed_count']++;
                } elseif ($ac !== '' || $az !== '') {
                    $nacByDev[$dId]['authenticated_count']++;
                }
            }
        }

        // Active alerts
        $alertsByDev = [];
        if (Schema::hasTable('alerts') && Schema::hasTable('alert_rules')) {
            foreach (DB::table('alerts as a')->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')->select(['a.device_id', 'a.severity', 'r.name as rule'])->whereIn('a.device_id', $devIds)->where('a.state', 1)->get() as $al) {
                $alertsByDev[(int) $al->device_id][] = [
                    'rule' => (string) ($al->rule ?? 'Alert'),
                    'severity' => (string) ($al->severity ?? 'warning'),
                ];
            }
        }

        // CPU & Memory
        $cpuByDev = [];
        if (Schema::hasTable('processors')) {
            foreach (DB::table('processors')->select(['device_id', 'processor_usage'])->whereIn('device_id', $devIds)->get() as $pr) {
                $cpuByDev[(int) $pr->device_id][] = (float) $pr->processor_usage;
            }
        }
        $memByDev = [];
        if (Schema::hasTable('mempools')) {
            foreach (DB::table('mempools')->select(['device_id', 'mempool_perc'])->whereIn('device_id', $devIds)->get() as $mp) {
                $memByDev[(int) $mp->device_id][] = (float) $mp->mempool_perc;
            }
        }

        // LLDP / CDP links
        $linksByDev = [];
        if (Schema::hasTable('links')) {
            foreach (DB::table('links')->select(['local_device_id', 'local_port_id', 'remote_hostname', 'remote_port', 'protocol'])->whereIn('local_device_id', $devIds)->get() as $lnk) {
                $dId = (int) $lnk->local_device_id;
                $lp = $portById[(int) $lnk->local_port_id]['ifName'] ?? ('port#'.$lnk->local_port_id);
                $rHost = trim((string) ($lnk->remote_hostname ?? ''));
                $rPort = trim((string) ($lnk->remote_port ?? ''));
                if ($rHost === '') {
                    continue;
                }
                $linksByDev[$dId][] = [
                    'key' => "{$lp}=>{$rHost}:{$rPort}",
                    'local_port' => $lp,
                    'remote_hostname' => $rHost,
                    'remote_port' => $rPort,
                    'protocol' => (string) ($lnk->protocol ?? ''),
                ];
            }
        }

        // Assemble per-device record + Oxidized config hash (for up to 10 devices per snapshot to stay fast)
        $oxBudget = 10;
        foreach ($devices as $dev) {
            $dId = (int) $dev['device_id'];
            $hostname = (string) $dev['hostname'];
            $cpus = $cpuByDev[$dId] ?? [];
            $mems = $memByDev[$dId] ?? [];
            $vlans = array_values(array_unique($vlansByDev[$dId] ?? []));
            sort($vlans);

            $cfgMeta = ['available' => false, 'sha256' => null, 'line_count' => null];
            if ($oxBudget > 0 && class_exists(Oxidized::class)) {
                $oxBudget--;
                try {
                    $ox = new Oxidized();
                    $rawCfg = $ox->getContent('/node/fetch/'.$hostname);
                    if (is_string($rawCfg) && trim($rawCfg) !== '') {
                        $cfgMeta = [
                            'available' => true,
                            'sha256' => hash('sha256', $rawCfg),
                            'line_count' => substr_count($rawCfg, "\n") + 1,
                        ];
                    }
                } catch (Throwable) {
                    // Oxidized unavailable or node not backed up
                }
            }

            $out[(string) $dId] = [
                'device_id' => $dId,
                'hostname' => $hostname,
                'availability' => [
                    'status' => (int) ($dev['status'] ?? 0),
                    'uptime' => (int) ($dev['uptime'] ?? 0),
                    'version' => (string) ($dev['version'] ?? ''),
                    'hardware' => (string) ($dev['hardware'] ?? ''),
                    'active_alerts' => $alertsByDev[$dId] ?? [],
                ],
                'ports' => $portsByDev[$dId] ?? [],
                'vlans_and_lacp' => [
                    'vlans' => $vlans,
                    'lacp_members' => $lacpByDev[$dId] ?? [],
                ],
                'routing_neighbors' => [
                    'bgp_peers' => $bgpByDev[$dId] ?? [],
                    'ospf_neighbors' => $ospfByDev[$dId] ?? [],
                ],
                'nac_sessions' => $nacByDev[$dId] ?? ['total' => 0, 'authenticated_count' => 0, 'failed_count' => 0],
                'cpu_memory' => [
                    'cpu_avg_pct' => $cpus !== [] ? round(array_sum($cpus) / count($cpus), 1) : null,
                    'cpu_max_pct' => $cpus !== [] ? round(max($cpus), 1) : null,
                    'mem_avg_pct' => $mems !== [] ? round(array_sum($mems) / count($mems), 1) : null,
                    'mem_max_pct' => $mems !== [] ? round(max($mems), 1) : null,
                ],
                'lldp_topology' => $linksByDev[$dId] ?? [],
                'configuration' => $cfgMeta,
            ];
        }

        return $out;
    }

    /**
     * Integrates with paulierco/librenms-semaphore when installed to attach live task status/output.
     *
     * @return array<string, mixed>
     */
    private function fetchSemaphoreTaskMeta(?int $taskId, ?int $projectId, string $templateName = '', bool $includeOutputTail = false): array
    {
        $meta = [
            'linked' => $taskId !== null && $taskId > 0,
            'project_id' => $projectId,
            'task_id' => $taskId,
            'template_name' => $templateName !== '' ? $templateName : null,
            'status' => null,
            'output_tail' => null,
        ];

        if ($taskId === null || $taskId <= 0 || ! function_exists('app')) {
            return $meta;
        }

        $cls = 'LibreNMS\\Plugins\\Semaphore\\Services\\TaskService';
        if (! class_exists($cls)) {
            return $meta;
        }

        try {
            $svc = app()->make($cls);
            $res = $svc->taskWithOutput($taskId, $projectId);
            if (is_array($res)) {
                $task = is_array($res['task'] ?? null) ? $res['task'] : $res;
                $meta['status'] = $task['status'] ?? null;
                $meta['template_name'] = $task['tpl_alias'] ?? ($task['template_name'] ?? $meta['template_name']);
                $meta['started'] = $task['start'] ?? null;
                $meta['ended'] = $task['end'] ?? null;
                if ($includeOutputTail && isset($res['output']) && is_array($res['output'])) {
                    $lines = array_map(static fn ($r) => is_array($r) ? (string) ($r['output'] ?? '') : (string) $r, array_slice($res['output'], -15));
                    $meta['output_tail'] = implode("\n", array_filter($lines, static fn (string $l): bool => trim($l) !== ''));
                }
            }
        } catch (Throwable) {
            // Semaphore query failed gracefully — keep local metadata
        }

        return $meta;
    }

    /** @param array<string, mixed> $snapshot */
    private function saveSnapshot(array $snapshot): void
    {
        if (! is_dir($this->snapshotDir)) {
            @mkdir($this->snapshotDir, 0750, true);
        }
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $snapshot['snapshot_id']) ?: 'chg_unknown';
        $path = $this->snapshotDir.'/'.$id.'.json';
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        $encoded = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (is_string($encoded) && @file_put_contents($tmp, $encoded, LOCK_EX) !== false) {
            @rename($tmp, $path);
        } else {
            @unlink($tmp);
        }

        // Auto-prune oldest snapshots beyond MAX_SNAPSHOTS
        $files = glob($this->snapshotDir.'/chg_*.json') ?: [];
        if (count($files) > self::MAX_SNAPSHOTS) {
            sort($files);
            foreach (array_slice($files, 0, count($files) - self::MAX_SNAPSHOTS) as $old) {
                @unlink($old);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function loadSnapshot(string $snapshotId): ?array
    {
        $id = preg_replace('/[^a-zA-Z0-9_-]/', '', $snapshotId) ?: '';
        if ($id === '' || ! str_starts_with($id, 'chg_')) {
            return null;
        }
        $path = $this->snapshotDir.'/'.$id.'.json';
        if (! is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if (! is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $snapshot */
    private function isSnapshotAuthorized(array $snapshot): bool
    {
        if ($this->allowedDeviceIds === null) {
            return true;
        }
        foreach ((array) ($snapshot['device_ids'] ?? []) as $dId) {
            if (! in_array((int) $dId, $this->allowedDeviceIds, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $snapshot */
    private function assertSnapshotAuthorized(array $snapshot): void
    {
        if (! $this->isSnapshotAuthorized($snapshot)) {
            throw new RuntimeException('Access denied to one or more devices in this change snapshot.', 403);
        }
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, int>
     */
    private static function summarizeSnapshot(array $snapshot): array
    {
        $portsUp = 0;
        $bgpEst = 0;
        $ospfFull = 0;
        $nacAuth = 0;
        $lldpLinks = 0;
        $configsHashed = 0;

        foreach ((array) ($snapshot['devices'] ?? []) as $d) {
            if (! is_array($d)) {
                continue;
            }
            foreach ((array) ($d['ports'] ?? []) as $p) {
                if (strtolower((string) ($p['ifOperStatus'] ?? '')) === 'up') {
                    $portsUp++;
                }
            }
            foreach ((array) (($d['routing_neighbors'] ?? [])['bgp_peers'] ?? []) as $b) {
                if (strtolower((string) ($b['state'] ?? '')) === 'established') {
                    $bgpEst++;
                }
            }
            foreach ((array) (($d['routing_neighbors'] ?? [])['ospf_neighbors'] ?? []) as $o) {
                if (strtolower((string) ($o['state'] ?? '')) === 'full') {
                    $ospfFull++;
                }
            }
            $nacAuth += (int) (($d['nac_sessions'] ?? [])['authenticated_count'] ?? 0);
            $lldpLinks += count((array) ($d['lldp_topology'] ?? []));
            if (! empty(($d['configuration'] ?? [])['sha256'])) {
                $configsHashed++;
            }
        }

        return [
            'ports_up' => $portsUp,
            'bgp_established' => $bgpEst,
            'ospf_full' => $ospfFull,
            'nac_authenticated' => $nacAuth,
            'lldp_neighbors' => $lldpLinks,
            'oxidized_configs_hashed' => $configsHashed,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<string, array<string, mixed>>
     */
    private static function indexByKey(array $rows, string $key): array
    {
        $map = [];
        foreach ($rows as $r) {
            if (is_array($r) && isset($r[$key]) && (string) $r[$key] !== '') {
                $map[(string) $r[$key]] = $r;
            }
        }

        return $map;
    }
}
