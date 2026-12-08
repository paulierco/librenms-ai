<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * Persistent AI Incident Investigation Engine (v2.12.0).
 *
 * Combines alert correlation, LLDP/CDP blast-radius topology, maintenance-window awareness,
 * ServiceNow association, recovery detection, recurring incident identification,
 * shift handover reporting, and automatic post-incident reports into a single
 * persistent incident lifecycle (`INC-AI-0001`, `INC-AI-0002`, ...) with atomic flock locking.
 */
final class IncidentEngineService
{
    private const MAX_INCIDENTS = 250;

    private readonly string $storePath;
    private readonly string $lockPath;

    /** @param array<int, int>|null $allowedDeviceIds */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
        ?string $baseDir = null,
    ) {
        if ($baseDir !== null && $baseDir !== '') {
            $dir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $dir = storage_path('app/librenms-ai/incidents');
        } else {
            $dir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-incidents';
        }
        $this->storePath = $dir.'/store.json';
        $this->lockPath = $dir.'/store.lock';
    }

    /**
     * Live LibreNMS sync: pulls active alerts, LLDP/CDP topology, active maintenance windows,
     * and recent config-change eventlogs, then runs deterministic reconciliation to create,
     * deduplicate, update, or resolve persistent incidents.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function syncFromLibreNms(array $args = []): array
    {
        $statusFilter = strtolower(trim((string) ($args['status'] ?? 'open')));
        $limit = max(1, min(50, (int) ($args['limit'] ?? 20)));

        $activeAlerts = $this->fetchLiveActiveAlerts();
        $devIds = array_values(array_unique(array_map(static fn (array $a): int => (int) $a['device_id'], $activeAlerts)));
        $edges = $devIds !== [] ? $this->fetchLiveTopologyEdges($devIds) : [];
        $maintMap = $devIds !== [] ? $this->fetchActiveMaintenanceWindows($devIds) : [];
        $cfgChangeMap = $devIds !== [] ? $this->fetchRecentConfigChanges($devIds) : [];

        $reconciled = $this->reconcile($activeAlerts, $edges, $maintMap, $cfgChangeMap);

        $filtered = $this->filterIncidentsForUser($reconciled['all_incidents'], $statusFilter, $limit);

        return [
            'source' => 'native_db',
            'synced_at' => gmdate('c'),
            'created_ids' => $reconciled['created_ids'],
            'updated_ids' => $reconciled['updated_ids'],
            'resolved_ids' => $reconciled['resolved_ids'],
            'open_count' => $reconciled['open_count'],
            'resolved_count' => $reconciled['resolved_count'],
            'incidents' => array_map([self::class, 'toCardSummary'], $filtered),
        ];
    }

    /**
     * Pure-PHP deterministic reconciliation engine (100% unit-testable without DB).
     *
     * @param array<int, array<string, mixed>> $activeAlerts
     * @param array<int, array{local_device_id: int, remote_device_id: int}> $topologyEdges
     * @param array<int, string> $maintenanceByDeviceId Map of device_id => maintenance window title
     * @param array<int, string> $recentConfigChanges Map of device_id => recent change note
     * @return array{
     *   created_ids: array<int, string>,
     *   updated_ids: array<int, string>,
     *   resolved_ids: array<int, string>,
     *   open_count: int,
     *   resolved_count: int,
     *   all_incidents: array<int, array<string, mixed>>
     * }
     */
    public function reconcile(
        array $activeAlerts,
        array $topologyEdges = [],
        array $maintenanceByDeviceId = [],
        array $recentConfigChanges = []
    ): array {
        return $this->withLock(function (array $store) use ($activeAlerts, $topologyEdges, $maintenanceByDeviceId, $recentConfigChanges): array {
            $now = gmdate('c');
            $clusters = self::clusterAlerts($activeAlerts, $topologyEdges);

            $activeAlertIdSet = [];
            foreach ($activeAlerts as $a) {
                $activeAlertIdSet[(int) ($a['alert_id'] ?? 0)] = true;
            }

            $createdIds = [];
            $updatedIds = [];
            $resolvedIds = [];
            $touchedIncidentIds = [];

            // 1. Match each active alert cluster to an existing OPEN incident or create a new one
            foreach ($clusters as $cl) {
                $evidence = self::buildEvidenceAndRootCause($cl, $topologyEdges, $maintenanceByDeviceId, $recentConfigChanges);
                $fp = self::computeFingerprint($evidence['root_device_id'], $evidence['primary_location'], $evidence['category']);

                // Find matching open incident by fingerprint OR overlapping alert_id/root_device_id
                $matchIdx = null;
                foreach ($store['incidents'] as $idx => $inc) {
                    if (($inc['status'] ?? '') !== 'open') {
                        continue;
                    }
                    if (($inc['fingerprint'] ?? '') === $fp) {
                        $matchIdx = $idx;
                        break;
                    }
                    $overlapAlerts = array_intersect((array) ($inc['alert_ids'] ?? []), $cl['alert_ids']);
                    if ($overlapAlerts !== []) {
                        $matchIdx = $idx;
                        break;
                    }
                    if ($evidence['root_device_id'] > 0 && (int) ($inc['root_device_id'] ?? 0) === $evidence['root_device_id']) {
                        $matchIdx = $idx;
                        break;
                    }
                }

                if ($matchIdx !== null) {
                    $inc = $store['incidents'][$matchIdx];
                    $prevDevCount = count((array) ($inc['affected_device_ids'] ?? []));
                    $prevAlertCount = count((array) ($inc['alert_ids'] ?? []));

                    $mergedDevIds = array_values(array_unique(array_merge((array) ($inc['affected_device_ids'] ?? []), $cl['device_ids'])));
                    $mergedHostnames = array_values(array_unique(array_merge((array) ($inc['affected_hostnames'] ?? []), $cl['hostnames'])));
                    $mergedAlertIds = array_values(array_unique(array_merge((array) ($inc['alert_ids'] ?? []), $cl['alert_ids'])));
                    $mergedLocations = array_values(array_unique(array_merge((array) ($inc['locations'] ?? []), $cl['locations'])));

                    $changed = count($mergedDevIds) !== $prevDevCount
                        || count($mergedAlertIds) !== $prevAlertCount
                        || ($inc['severity'] ?? '') !== $evidence['severity'];

                    $inc['severity'] = self::higherSeverity((string) ($inc['severity'] ?? 'warning'), $evidence['severity']);
                    $inc['affected_device_ids'] = $mergedDevIds;
                    $inc['affected_hostnames'] = $mergedHostnames;
                    $inc['affected_devices_count'] = count($mergedDevIds);
                    $inc['alert_ids'] = $mergedAlertIds;
                    $inc['related_alerts_count'] = count($mergedAlertIds);
                    $inc['locations'] = $mergedLocations;
                    $inc['locations_count'] = max(1, count($mergedLocations));
                    $inc['in_maintenance'] = $evidence['in_maintenance'];
                    $inc['maintenance_windows'] = $evidence['maintenance_windows'];
                    $inc['supporting_evidence'] = $evidence['supporting_evidence'];
                    $inc['updated_at'] = $now;

                    if ($changed) {
                        $inc['update_count'] = (int) ($inc['update_count'] ?? 0) + 1;
                        $inc['timeline'][] = [
                            'at' => $now,
                            'event' => sprintf(
                                'Incident updated: %d affected device(s), %d related alert(s).',
                                count($mergedDevIds),
                                count($mergedAlertIds)
                            ),
                        ];
                        $updatedIds[] = (string) $inc['incident_id'];
                    }

                    $store['incidents'][$matchIdx] = $inc;
                    $touchedIncidentIds[(string) $inc['incident_id']] = true;
                } else {
                    // Check for recurring incidents with the same fingerprint in last 30 days
                    $prevIds = [];
                    $cutoff = time() - (30 * 86400);
                    foreach ($store['incidents'] as $old) {
                        if (($old['status'] ?? '') === 'resolved' && ($old['fingerprint'] ?? '') === $fp) {
                            $ts = strtotime((string) ($old['created_at'] ?? '')) ?: 0;
                            if ($ts >= $cutoff) {
                                $prevIds[] = (string) $old['incident_id'];
                            }
                        }
                    }

                    $seq = (int) ($store['next_seq'] ?? 1);
                    $store['next_seq'] = $seq + 1;
                    $incId = sprintf('INC-AI-%04d', $seq);

                    $inc = [
                        'incident_id' => $incId,
                        'status' => 'open',
                        'severity' => $evidence['severity'],
                        'title' => $evidence['title'],
                        'fingerprint' => $fp,
                        'category' => $evidence['category'],
                        'root_device_id' => $evidence['root_device_id'],
                        'root_hostname' => $evidence['root_hostname'],
                        'affected_device_ids' => $cl['device_ids'],
                        'affected_hostnames' => $cl['hostnames'],
                        'affected_devices_count' => count($cl['device_ids']),
                        'alert_ids' => $cl['alert_ids'],
                        'related_alerts_count' => count($cl['alert_ids']),
                        'locations' => $cl['locations'],
                        'locations_count' => max(1, count($cl['locations'])),
                        'probable_root_cause' => $evidence['probable_root_cause'],
                        'supporting_evidence' => $evidence['supporting_evidence'],
                        'recommended_action' => $evidence['recommended_action'],
                        'in_maintenance' => $evidence['in_maintenance'],
                        'maintenance_windows' => $evidence['maintenance_windows'],
                        'is_recurring' => $prevIds !== [],
                        'recurring_count' => count($prevIds) + 1,
                        'previous_incident_ids' => $prevIds,
                        'servicenow' => null,
                        'ai_summary' => null,
                        'post_incident_report' => null,
                        'update_count' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                        'resolved_at' => null,
                        'mttr_seconds' => null,
                        'timeline' => [
                            [
                                'at' => $now,
                                'event' => sprintf(
                                    'Incident %s created (%s): %d device(s), %d alert(s)%s.',
                                    $incId,
                                    $evidence['severity'],
                                    count($cl['device_ids']),
                                    count($cl['alert_ids']),
                                    $prevIds !== [] ? ' [RECURRING #'.(count($prevIds) + 1).']' : ''
                                ),
                            ],
                        ],
                    ];

                    array_unshift($store['incidents'], $inc);
                    $createdIds[] = $incId;
                    $touchedIncidentIds[$incId] = true;
                }
            }

            // 2. Recovery detection: resolve open incidents whose linked alerts are all cleared
            foreach ($store['incidents'] as $idx => $inc) {
                if (($inc['status'] ?? '') !== 'open') {
                    continue;
                }
                $incId = (string) ($inc['incident_id'] ?? '');
                if (isset($touchedIncidentIds[$incId])) {
                    continue;
                }
                $stillActive = false;
                foreach ((array) ($inc['alert_ids'] ?? []) as $aid) {
                    if (isset($activeAlertIdSet[(int) $aid])) {
                        $stillActive = true;
                        break;
                    }
                }
                if (! $stillActive) {
                    $createdTs = strtotime((string) ($inc['created_at'] ?? '')) ?: time();
                    $mttr = max(0, time() - $createdTs);
                    $inc['status'] = 'resolved';
                    $inc['resolved_at'] = $now;
                    $inc['updated_at'] = $now;
                    $inc['mttr_seconds'] = $mttr;
                    $inc['timeline'][] = [
                        'at' => $now,
                        'event' => 'Recovery detected: all linked LibreNMS alerts cleared (MTTR: '.self::formatDuration($mttr).').',
                    ];
                    $inc['post_incident_report'] = self::generatePostIncidentReport($inc);
                    $store['incidents'][$idx] = $inc;
                    $resolvedIds[] = $incId;
                }
            }

            // Prune oldest resolved incidents beyond MAX_INCIDENTS while always keeping open ones
            if (count($store['incidents']) > self::MAX_INCIDENTS) {
                $open = array_values(array_filter($store['incidents'], static fn (array $i): bool => ($i['status'] ?? '') === 'open'));
                $closed = array_values(array_filter($store['incidents'], static fn (array $i): bool => ($i['status'] ?? '') !== 'open'));
                $store['incidents'] = array_merge($open, array_slice($closed, 0, max(0, self::MAX_INCIDENTS - count($open))));
            }

            $openCount = count(array_filter($store['incidents'], static fn (array $i): bool => ($i['status'] ?? '') === 'open'));
            $resolvedCount = count($store['incidents']) - $openCount;

            return [
                'store' => $store,
                'result' => [
                    'created_ids' => $createdIds,
                    'updated_ids' => $updatedIds,
                    'resolved_ids' => $resolvedIds,
                    'open_count' => $openCount,
                    'resolved_count' => $resolvedCount,
                    'all_incidents' => $store['incidents'],
                ],
            ];
        });
    }

    /**
     * Retrieves a single persistent incident by ID (RBAC-checked).
     *
     * @return array<string, mixed>|null
     */
    public function getIncident(string $incidentId): ?array
    {
        $id = strtoupper(trim($incidentId));
        $store = $this->readStoreUnsafe();
        foreach ($store['incidents'] as $inc) {
            if (strtoupper((string) ($inc['incident_id'] ?? '')) === $id) {
                if (! $this->isIncidentAuthorized($inc)) {
                    throw new RuntimeException("Access denied to incident {$id}.", 403);
                }

                return $inc;
            }
        }

        return null;
    }

    /**
     * Attaches AI deep-investigation findings to a persistent incident (used by `ai:watch`).
     */
    public function attachAiInvestigation(string $incidentId, string $aiMarkdown): ?array
    {
        $id = strtoupper(trim($incidentId));

        return $this->withLock(static function (array $store) use ($id, $aiMarkdown): array {
            $found = null;
            foreach ($store['incidents'] as $idx => $inc) {
                if (strtoupper((string) ($inc['incident_id'] ?? '')) === $id) {
                    $inc['ai_summary'] = $aiMarkdown;
                    $inc['updated_at'] = gmdate('c');
                    $inc['timeline'][] = [
                        'at' => gmdate('c'),
                        'event' => 'Autonomous AI deep investigation attached.',
                    ];
                    $store['incidents'][$idx] = $inc;
                    $found = $inc;
                    break;
                }
            }

            return ['store' => $store, 'result' => $found];
        });
    }

    /**
     * Associates a ServiceNow (or Jira/GLPI) ticket with a persistent incident,
     * optionally auto-creating it via TicketingService when `auto_create` is true.
     *
     * @return array<string, mixed>
     */
    public function linkTicket(
        string $incidentId,
        string $ticketNumber = '',
        string $ticketUrl = '',
        string $provider = 'servicenow',
        bool $autoCreate = false
    ): array {
        $inc = $this->getIncident($incidentId);
        if ($inc === null) {
            throw new RuntimeException("Incident '{$incidentId}' not found.");
        }

        $num = trim($ticketNumber);
        $url = trim($ticketUrl);
        $prov = strtolower(trim($provider)) ?: 'servicenow';

        if ($autoCreate && $num === '') {
            $tSvc = TicketingService::fromSettings();
            if (! $tSvc->isConfigured()) {
                throw new RuntimeException('Ticketing integration is not configured in LibreNMS AI Settings.');
            }
            $priority = ($inc['severity'] ?? '') === 'critical' ? 'Critical' : 'High';
            $title = sprintf('[%s] %s (%d devices)', $inc['incident_id'], $inc['title'], (int) $inc['affected_devices_count']);
            $desc = self::renderIncidentCardMarkdown($inc);
            $created = $tSvc->createTicket($title, $desc, $priority);
            $num = (string) ($created['ticket_id'] ?? '');
            $url = (string) ($created['ticket_url'] ?? '');
            $prov = (string) ($created['provider'] ?? $prov);
        }

        if ($num === '') {
            throw new RuntimeException('Provide ticket_number (e.g. INC0012345) or set auto_create=true.');
        }

        $id = strtoupper(trim($incidentId));
        $ticketData = [
            'provider' => $prov,
            'number' => $num,
            'url' => $url,
            'linked_at' => gmdate('c'),
        ];

        return $this->withLock(static function (array $store) use ($id, $ticketData): array {
            $updated = null;
            foreach ($store['incidents'] as $idx => $row) {
                if (strtoupper((string) ($row['incident_id'] ?? '')) === $id) {
                    $row['servicenow'] = $ticketData;
                    $row['updated_at'] = gmdate('c');
                    $row['timeline'][] = [
                        'at' => gmdate('c'),
                        'event' => sprintf('Linked %s ticket %s.', strtoupper($ticketData['provider']), $ticketData['number']),
                    ];
                    $store['incidents'][$idx] = $row;
                    $updated = $row;
                    break;
                }
            }

            return ['store' => $store, 'result' => $updated];
        });
    }

    /**
     * Generates a Shift Handover Report across open incidents, recently resolved incidents,
     * recurring hotspots, and pending ServiceNow tickets.
     *
     * @return array<string, mixed>
     */
    public function buildShiftHandover(int $hours = 12): array
    {
        $hours = max(1, min(168, $hours));
        $cutoff = time() - ($hours * 3600);
        $store = $this->readStoreUnsafe();
        $visible = $this->filterIncidentsForUser($store['incidents'], 'all', self::MAX_INCIDENTS);

        $open = [];
        $recentlyResolved = [];
        $recurringHotspots = [];
        $unlinkedCritical = [];

        foreach ($visible as $inc) {
            if (($inc['status'] ?? '') === 'open') {
                $open[] = self::toCardSummary($inc);
                if (($inc['severity'] ?? '') === 'critical' && empty($inc['servicenow']['number'])) {
                    $unlinkedCritical[] = (string) $inc['incident_id'];
                }
            } else {
                $resTs = strtotime((string) ($inc['resolved_at'] ?? '')) ?: 0;
                if ($resTs >= $cutoff) {
                    $recentlyResolved[] = self::toCardSummary($inc);
                }
            }
            if (! empty($inc['is_recurring'])) {
                $recurringHotspots[] = [
                    'incident_id' => (string) $inc['incident_id'],
                    'title' => (string) $inc['title'],
                    'root_hostname' => (string) ($inc['root_hostname'] ?? ''),
                    'recurring_count' => (int) ($inc['recurring_count'] ?? 2),
                    'status' => (string) ($inc['status'] ?? ''),
                ];
            }
        }

        $md = "## NOC Shift Handover Report (Last {$hours}h)\n\n";
        $md .= sprintf(
            "- **Open Incidents:** %d | **Resolved (%dh):** %d | **Recurring Hotspots:** %d | **Critical Missing ServiceNow Ticket:** %d\n\n",
            count($open),
            $hours,
            count($recentlyResolved),
            count($recurringHotspots),
            count($unlinkedCritical)
        );
        if ($open !== []) {
            $md .= "### Active Open Incidents\n";
            foreach ($open as $o) {
                $sn = ! empty($o['servicenow_number']) ? " | Ticket: `{$o['servicenow_number']}`" : ' | Ticket: _unlinked_';
                $maint = ! empty($o['in_maintenance']) ? ' [MAINTENANCE]' : '';
                $md .= sprintf(
                    "- **%s** (`%s`%s) — %s | %d device(s), %d alert(s)%s\n  - Root cause: %s\n",
                    $o['incident_id'],
                    strtoupper((string) $o['severity']),
                    $maint,
                    $o['title'],
                    $o['affected_devices_count'],
                    $o['related_alerts_count'],
                    $sn,
                    $o['probable_root_cause']
                );
            }
            $md .= "\n";
        }
        if ($recentlyResolved !== []) {
            $md .= "### Resolved in Last {$hours}h\n";
            foreach ($recentlyResolved as $r) {
                $md .= sprintf(
                    "- **%s** — %s | MTTR: %s | %d device(s)\n",
                    $r['incident_id'],
                    $r['title'],
                    $r['mttr_human'] ?? 'n/a',
                    $r['affected_devices_count']
                );
            }
        }

        return [
            'source' => 'native_db',
            'window_hours' => $hours,
            'generated_at' => gmdate('c'),
            'open_incidents' => $open,
            'recently_resolved' => $recentlyResolved,
            'recurring_hotspots' => array_slice($recurringHotspots, 0, 15),
            'critical_missing_ticket' => $unlinkedCritical,
            'markdown' => $md,
        ];
    }

    /**
     * Finds previously resolved incidents similar to a query, hostname, or symptom (`/find-similar`).
     *
     * @return array<string, mixed>
     */
    public function findSimilar(string $query, int $limit = 10): array
    {
        $limit = max(1, min(25, $limit));
        $tokens = array_values(array_unique(array_filter(
            preg_split('/[^a-z0-9._-]+/', strtolower(trim($query))) ?: [],
            static fn (string $t): bool => strlen($t) >= 2
        )));

        $store = $this->readStoreUnsafe();
        $visible = $this->filterIncidentsForUser($store['incidents'], 'resolved', self::MAX_INCIDENTS);

        $scored = [];
        foreach ($visible as $inc) {
            $haystack = strtolower(
                (string) ($inc['title'] ?? '').' '
                .(string) ($inc['root_hostname'] ?? '').' '
                .(string) ($inc['probable_root_cause'] ?? '').' '
                .(string) ($inc['category'] ?? '').' '
                .implode(' ', (array) ($inc['supporting_evidence'] ?? [])).' '
                .implode(' ', (array) ($inc['locations'] ?? []))
            );
            $score = 0;
            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $score += 10;
                }
            }
            if ($tokens === [] || $score > 0) {
                $card = self::toCardSummary($inc);
                $card['similarity_score'] = $score;
                $card['recommended_action'] = (string) ($inc['recommended_action'] ?? '');
                $scored[] = $card;
            }
        }

        usort($scored, static fn (array $a, array $b): int => ($b['similarity_score'] ?? 0) <=> ($a['similarity_score'] ?? 0));

        return [
            'source' => 'native_db',
            'query' => $query,
            'matches_count' => count($scored),
            'similar_incidents' => array_slice($scored, 0, $limit),
        ];
    }

    /**
     * Generates a complete Markdown Post-Incident Report (PIR) when an incident resolves.
     *
     * @param array<string, mixed> $inc
     */
    public static function generatePostIncidentReport(array $inc): string
    {
        $mttr = isset($inc['mttr_seconds']) ? self::formatDuration((int) $inc['mttr_seconds']) : 'ongoing';
        $sn = ! empty($inc['servicenow']['number']) ? (string) $inc['servicenow']['number'] : 'None linked';
        $lines = [
            "# Post-Incident Report — {$inc['incident_id']}",
            '',
            "**Title:** {$inc['title']}",
            "**Severity:** ".strtoupper((string) ($inc['severity'] ?? 'warning'))." | **Status:** ".strtoupper((string) ($inc['status'] ?? 'resolved')),
            "**Opened:** ".(string) ($inc['created_at'] ?? '')." | **Resolved:** ".(string) ($inc['resolved_at'] ?? 'n/a')." | **MTTR:** {$mttr}",
            "**Impact:** ".(int) ($inc['affected_devices_count'] ?? 0)." affected device(s), ".(int) ($inc['related_alerts_count'] ?? 0)." related alert(s), ".(int) ($inc['locations_count'] ?? 1)." location(s)",
            "**ServiceNow / Ticket:** {$sn}",
            '',
            '## Probable Root Cause',
            (string) ($inc['probable_root_cause'] ?? 'Under investigation.'),
            '',
            '## Supporting Evidence',
        ];
        foreach ((array) ($inc['supporting_evidence'] ?? []) as $ev) {
            $lines[] = '- '.$ev;
        }
        $lines[] = '';
        $lines[] = '## Recommended Preventive Action';
        $lines[] = (string) ($inc['recommended_action'] ?? 'Review device logs and configuration history.');
        $lines[] = '';
        $lines[] = '## Timeline';
        foreach ((array) ($inc['timeline'] ?? []) as $ev) {
            $lines[] = sprintf('- `%s` — %s', (string) ($ev['at'] ?? ''), (string) ($ev['event'] ?? ''));
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $inc */
    public static function renderIncidentCardMarkdown(array $inc): string
    {
        $sev = strtoupper((string) ($inc['severity'] ?? 'warning'));
        $maint = ! empty($inc['in_maintenance']) ? ' *(Maintenance Window)*' : '';
        $rec = ! empty($inc['is_recurring']) ? ' *(Recurring #'.(int) ($inc['recurring_count'] ?? 2).')*' : '';
        $lines = [
            "### [{$sev}] {$inc['incident_id']} — {$inc['title']}{$maint}{$rec}",
            sprintf(
                '**Affected devices:** %d | **Related alerts:** %d | **Locations:** %d',
                (int) ($inc['affected_devices_count'] ?? 0),
                (int) ($inc['related_alerts_count'] ?? 0),
                (int) ($inc['locations_count'] ?? 1)
            ),
            '',
            '**Probable root cause:** '.(string) ($inc['probable_root_cause'] ?? ''),
            '',
            '**Supporting evidence:**',
        ];
        foreach ((array) ($inc['supporting_evidence'] ?? []) as $e) {
            $lines[] = '- '.$e;
        }
        $lines[] = '';
        $lines[] = '**Recommended action:** '.(string) ($inc['recommended_action'] ?? '');

        return implode("\n", $lines);
    }

    /**
     * Groups simultaneous alerts into consolidated incident clusters using LLDP/CDP
     * connected components and shared location/time proximity.
     *
     * @param array<int, array<string, mixed>> $alerts
     * @param array<int, array{local_device_id: int, remote_device_id: int}> $edges
     * @return array<int, array<string, mixed>>
     */
    private static function clusterAlerts(array $alerts, array $edges): array
    {
        if ($alerts === []) {
            return [];
        }

        // Union-Find over device_ids present in active alerts
        $parent = [];
        $find = static function (int $x) use (&$parent, &$find): int {
            if (! isset($parent[$x])) {
                $parent[$x] = $x;
            }
            if ($parent[$x] !== $x) {
                $parent[$x] = $find($parent[$x]);
            }

            return $parent[$x];
        };
        $union = static function (int $a, int $b) use (&$parent, &$find): void {
            $ra = $find($a);
            $rb = $find($b);
            if ($ra !== $rb) {
                $parent[$rb] = $ra;
            }
        };

        $byDev = [];
        $byLoc = [];
        foreach ($alerts as $a) {
            $dId = (int) ($a['device_id'] ?? 0);
            if ($dId <= 0) {
                continue;
            }
            $find($dId);
            $byDev[$dId][] = $a;
            $loc = trim((string) ($a['location'] ?? ''));
            if ($loc !== '') {
                $byLoc[$loc][] = $dId;
            }
        }

        // Union LLDP/CDP neighbors that are both alerting
        foreach ($edges as $e) {
            $u = (int) ($e['local_device_id'] ?? 0);
            $v = (int) ($e['remote_device_id'] ?? 0);
            if (isset($byDev[$u], $byDev[$v])) {
                $union($u, $v);
            }
        }

        // Union devices in the same location alerting within 15 minutes of each other
        foreach ($byLoc as $locDevs) {
            $uniq = array_values(array_unique($locDevs));
            if (count($uniq) < 2) {
                continue;
            }
            $firstDev = $uniq[0];
            $firstTs = self::earliestAlertTs($byDev[$firstDev]);
            for ($i = 1; $i < count($uniq); $i++) {
                $otherTs = self::earliestAlertTs($byDev[$uniq[$i]]);
                if ($firstTs === 0 || $otherTs === 0 || abs($otherTs - $firstTs) <= 900) {
                    $union($firstDev, $uniq[$i]);
                }
            }
        }

        $groups = [];
        foreach ($byDev as $dId => $devAlerts) {
            $root = $find($dId);
            if (! isset($groups[$root])) {
                $groups[$root] = ['device_ids' => [], 'hostnames' => [], 'alert_ids' => [], 'locations' => [], 'alerts' => []];
            }
            $groups[$root]['device_ids'][] = $dId;
            foreach ($devAlerts as $a) {
                $groups[$root]['alerts'][] = $a;
                $groups[$root]['alert_ids'][] = (int) ($a['alert_id'] ?? 0);
                if (! empty($a['hostname'])) {
                    $groups[$root]['hostnames'][] = (string) $a['hostname'];
                }
                if (! empty($a['location'])) {
                    $groups[$root]['locations'][] = (string) $a['location'];
                }
            }
        }

        $out = [];
        foreach ($groups as $g) {
            $g['device_ids'] = array_values(array_unique($g['device_ids']));
            $g['hostnames'] = array_values(array_unique($g['hostnames']));
            $g['alert_ids'] = array_values(array_unique(array_filter($g['alert_ids'])));
            $g['locations'] = array_values(array_unique($g['locations']));
            $out[] = $g;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $cluster
     * @param array<int, array{local_device_id: int, remote_device_id: int}> $edges
     * @param array<int, string> $maintMap
     * @param array<int, string> $cfgChangeMap
     * @return array<string, mixed>
     */
    private static function buildEvidenceAndRootCause(array $cluster, array $edges, array $maintMap, array $cfgChangeMap): array
    {
        $devSet = array_fill_keys($cluster['device_ids'], true);
        $degree = [];
        foreach ($edges as $e) {
            $u = (int) $e['local_device_id'];
            $v = (int) $e['remote_device_id'];
            if (isset($devSet[$u], $devSet[$v])) {
                $degree[$u] = ($degree[$u] ?? 0) + 1;
                $degree[$v] = ($degree[$v] ?? 0) + 1;
            }
        }

        $earliestByDev = [];
        $hostByDev = [];
        $rules = [];
        $severity = 'warning';
        foreach ($cluster['alerts'] as $a) {
            $dId = (int) $a['device_id'];
            $ts = strtotime((string) ($a['timestamp'] ?? '')) ?: time();
            if (! isset($earliestByDev[$dId]) || $ts < $earliestByDev[$dId]) {
                $earliestByDev[$dId] = $ts;
            }
            $hostByDev[$dId] = (string) ($a['hostname'] ?? ('device#'.$dId));
            $rules[] = (string) ($a['rule'] ?? 'Alert');
            if (strtolower((string) ($a['severity'] ?? '')) === 'critical') {
                $severity = 'critical';
            }
        }
        if (count($cluster['device_ids']) >= 5) {
            $severity = 'critical';
        }

        // Rank root-cause device: earliest alert + LLDP hub degree + recent config change
        $minTs = min($earliestByDev);
        $bestDev = $cluster['device_ids'][0];
        $bestScore = -1;
        foreach ($cluster['device_ids'] as $dId) {
            $score = 0;
            if (($earliestByDev[$dId] ?? PHP_INT_MAX) <= $minTs + 60) {
                $score += 40;
            }
            $score += min(50, ($degree[$dId] ?? 0) * 10);
            if (isset($cfgChangeMap[$dId])) {
                $score += 25;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDev = $dId;
            }
        }

        $rootHost = $hostByDev[$bestDev] ?? ('device#'.$bestDev);
        $primaryLoc = $cluster['locations'][0] ?? 'unknown';
        $ruleSummary = implode(' ', array_slice(array_unique($rules), 0, 3));
        $category = preg_match('/down|unreach|icmp|ping/i', $ruleSummary) === 1
            ? 'connectivity_failure'
            : (preg_match('/bgp|ospf|route/i', $ruleSummary) === 1 ? 'routing_failure' : 'device_degradation');

        $evidence = [];
        if (count($cluster['device_ids']) > 1) {
            $evidence[] = "{$rootHost} alerted first among ".count($cluster['device_ids']).' affected devices.';
        } else {
            $evidence[] = "{$rootHost} triggered ".count($cluster['alert_ids']).' active alert(s): '.implode(', ', array_slice(array_unique($rules), 0, 3)).'.';
        }
        if (($degree[$bestDev] ?? 0) > 0) {
            $evidence[] = 'Downstream devices share an LLDP/CDP dependency with '.$rootHost.' ('.($degree[$bestDev]).' linked neighbor(s) alerting).';
        }
        if (isset($cfgChangeMap[$bestDev])) {
            $evidence[] = 'Recent configuration change recorded on '.$rootHost.': '.$cfgChangeMap[$bestDev].'.';
        }

        $maintWindows = [];
        foreach ($cluster['device_ids'] as $dId) {
            if (isset($maintMap[$dId])) {
                $maintWindows[] = $maintMap[$dId];
            }
        }
        $maintWindows = array_values(array_unique($maintWindows));
        $inMaint = $maintWindows !== [];
        if ($inMaint) {
            $evidence[] = 'Active LibreNMS maintenance window detected: '.implode(', ', $maintWindows).'.';
        }

        $title = count($cluster['device_ids']) > 1
            ? "{$rootHost} connectivity/upstream failure (".count($cluster['device_ids']).' devices)'
            : "{$rootHost} — ".(array_values(array_unique($rules))[0] ?? 'Active Alert');

        $probableRootCause = isset($cfgChangeMap[$bestDev])
            ? "{$rootHost} experienced {$category} following a recent configuration change."
            : (count($cluster['device_ids']) > 1
                ? "Upstream failure on {$rootHost} impacting ".(count($cluster['device_ids']) - 1).' downstream/co-located device(s).'
                : "Active {$category} on {$rootHost} (".(array_values(array_unique($rules))[0] ?? 'alert').').');

        $recommendedAction = isset($cfgChangeMap[$bestDev])
            ? "Verify {$rootHost} uplinks and inspect the recent Oxidized config diff (call oxidized_diff)."
            : "Inspect {$rootHost} uplink ports, power/chassis health, and LLDP neighbors first before investigating downstream symptoms.";

        return [
            'severity' => $severity,
            'title' => $title,
            'category' => $category,
            'root_device_id' => $bestDev,
            'root_hostname' => $rootHost,
            'primary_location' => $primaryLoc,
            'probable_root_cause' => $probableRootCause,
            'supporting_evidence' => $evidence,
            'recommended_action' => $recommendedAction,
            'in_maintenance' => $inMaint,
            'maintenance_windows' => $maintWindows,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchLiveActiveAlerts(): array
    {
        if (! Schema::hasTable('alerts')) {
            return [];
        }
        $qb = DB::table('alerts as a')
            ->leftJoin('devices as d', 'd.device_id', '=', 'a.device_id')
            ->leftJoin('locations as l', 'l.id', '=', 'd.location_id')
            ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
            ->select(['a.id as alert_id', 'a.device_id', 'd.hostname', 'l.location', 'r.name as rule', 'r.severity', 'a.timestamp'])
            ->where('a.state', 1)
            ->orderByDesc('a.timestamp')
            ->limit(500);

        if ($this->allowedDeviceIds !== null) {
            if ($this->allowedDeviceIds === []) {
                return [];
            }
            $qb->whereIn('a.device_id', $this->allowedDeviceIds);
        }

        return $qb->get()->map(static fn ($r) => (array) $r)->all();
    }

    /**
     * @param array<int, int> $devIds
     * @return array<int, array{local_device_id: int, remote_device_id: int}>
     */
    private function fetchLiveTopologyEdges(array $devIds): array
    {
        if (! Schema::hasTable('links')) {
            return [];
        }

        return DB::table('links')
            ->select(['local_device_id', 'remote_device_id'])
            ->whereIn('local_device_id', $devIds)
            ->whereIn('remote_device_id', $devIds)
            ->limit(2000)
            ->get()
            ->map(static fn ($r) => ['local_device_id' => (int) $r->local_device_id, 'remote_device_id' => (int) $r->remote_device_id])
            ->all();
    }

    /**
     * @param array<int, int> $devIds
     * @return array<int, string>
     */
    private function fetchActiveMaintenanceWindows(array $devIds): array
    {
        if (! Schema::hasTable('alert_schedule') || ! Schema::hasTable('alert_schedulables')) {
            return [];
        }
        $now = gmdate('Y-m-d H:i:s');
        $map = [];
        try {
            $rows = DB::table('alert_schedule as s')
                ->join('alert_schedulables as sc', 'sc.schedule_id', '=', 's.schedule_id')
                ->select(['sc.alert_schedulable_id as device_id', 's.title'])
                ->where('sc.alert_schedulable_type', 'device')
                ->whereIn('sc.alert_schedulable_id', $devIds)
                ->where('s.start', '<=', $now)
                ->where('s.end', '>=', $now)
                ->get();
            foreach ($rows as $r) {
                $map[(int) $r->device_id] = (string) ($r->title ?: 'Scheduled Maintenance');
            }
        } catch (Throwable) {
            // Schema variance — ignore gracefully
        }

        return $map;
    }

    /**
     * @param array<int, int> $devIds
     * @return array<int, string>
     */
    private function fetchRecentConfigChanges(array $devIds): array
    {
        if (! Schema::hasTable('eventlog')) {
            return [];
        }
        $since = gmdate('Y-m-d H:i:s', time() - 7200);
        $map = [];
        try {
            $rows = DB::table('eventlog')
                ->select(['device_id', 'message', 'datetime'])
                ->whereIn('device_id', $devIds)
                ->where('datetime', '>=', $since)
                ->where(static function ($w): void {
                    $w->where('message', 'like', '%config%')
                        ->orWhere('message', 'like', '%oxidized%')
                        ->orWhere('type', 'system');
                })
                ->orderByDesc('datetime')
                ->limit(100)
                ->get();
            foreach ($rows as $r) {
                $dId = (int) $r->device_id;
                if (! isset($map[$dId])) {
                    $map[$dId] = substr((string) ($r->message ?? ''), 0, 120).' ('.(string) ($r->datetime ?? '').')';
                }
            }
        } catch (Throwable) {
            // Ignore gracefully
        }

        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $incidents
     * @return array<int, array<string, mixed>>
     */
    private function filterIncidentsForUser(array $incidents, string $status, int $limit): array
    {
        $out = [];
        foreach ($incidents as $inc) {
            if (! $this->isIncidentAuthorized($inc)) {
                continue;
            }
            if ($status !== 'all' && ($inc['status'] ?? '') !== $status) {
                continue;
            }
            $out[] = $inc;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $inc */
    private function isIncidentAuthorized(array $inc): bool
    {
        if ($this->allowedDeviceIds === null) {
            return true;
        }
        foreach ((array) ($inc['affected_device_ids'] ?? []) as $dId) {
            if (in_array((int) $dId, $this->allowedDeviceIds, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $inc
     * @return array<string, mixed>
     */
    public static function toCardSummary(array $inc): array
    {
        return [
            'incident_id' => (string) ($inc['incident_id'] ?? ''),
            'status' => (string) ($inc['status'] ?? 'open'),
            'severity' => (string) ($inc['severity'] ?? 'warning'),
            'title' => (string) ($inc['title'] ?? ''),
            'affected_devices_count' => (int) ($inc['affected_devices_count'] ?? 0),
            'related_alerts_count' => (int) ($inc['related_alerts_count'] ?? 0),
            'locations_count' => (int) ($inc['locations_count'] ?? 1),
            'root_hostname' => (string) ($inc['root_hostname'] ?? ''),
            'probable_root_cause' => (string) ($inc['probable_root_cause'] ?? ''),
            'supporting_evidence' => (array) ($inc['supporting_evidence'] ?? []),
            'recommended_action' => (string) ($inc['recommended_action'] ?? ''),
            'in_maintenance' => ! empty($inc['in_maintenance']),
            'is_recurring' => ! empty($inc['is_recurring']),
            'recurring_count' => (int) ($inc['recurring_count'] ?? 1),
            'servicenow_number' => $inc['servicenow']['number'] ?? null,
            'has_post_incident_report' => ! empty($inc['post_incident_report']),
            'created_at' => (string) ($inc['created_at'] ?? ''),
            'resolved_at' => $inc['resolved_at'] ?? null,
            'mttr_human' => isset($inc['mttr_seconds']) ? self::formatDuration((int) $inc['mttr_seconds']) : null,
        ];
    }

    private static function computeFingerprint(int $rootDeviceId, string $location, string $category): string
    {
        return hash('sha256', $rootDeviceId.'|'.strtolower(trim($location)).'|'.$category);
    }

    private static function higherSeverity(string $a, string $b): string
    {
        return ($a === 'critical' || $b === 'critical') ? 'critical' : 'warning';
    }

    /** @param array<int, array<string, mixed>> $alerts */
    private static function earliestAlertTs(array $alerts): int
    {
        $min = 0;
        foreach ($alerts as $a) {
            $ts = strtotime((string) ($a['timestamp'] ?? '')) ?: 0;
            if ($ts > 0 && ($min === 0 || $ts < $min)) {
                $min = $ts;
            }
        }

        return $min;
    }

    private static function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return $seconds.'s';
        }
        $mins = intdiv($seconds, 60);
        if ($mins < 60) {
            return $mins.'m '.($seconds % 60).'s';
        }
        $hrs = intdiv($mins, 60);

        return $hrs.'h '.($mins % 60).'m';
    }

    /**
     * Executes a read-modify-write callback under an exclusive flock(LOCK_EX).
     *
     * @param callable(array<string, mixed>): array{store: array<string, mixed>, result: mixed} $fn
     * @return mixed
     */
    private function withLock(callable $fn): mixed
    {
        $dir = dirname($this->storePath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $fp = @fopen($this->lockPath, 'c+');
        if ($fp !== false) {
            @flock($fp, LOCK_EX);
        }
        try {
            $store = $this->readStoreUnsafe();
            $out = $fn($store);
            $newStore = $out['store'] ?? $store;
            $tmp = $this->storePath.'.tmp.'.bin2hex(random_bytes(4));
            $encoded = json_encode($newStore, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($encoded) && @file_put_contents($tmp, $encoded) !== false) {
                @rename($tmp, $this->storePath);
            } else {
                @unlink($tmp);
            }

            return $out['result'] ?? null;
        } finally {
            if ($fp !== false) {
                @flock($fp, LOCK_UN);
                @fclose($fp);
            }
        }
    }

    /** @return array{next_seq: int, incidents: array<int, array<string, mixed>>} */
    private function readStoreUnsafe(): array
    {
        if (! is_file($this->storePath)) {
            return ['next_seq' => 1, 'incidents' => []];
        }
        $raw = @file_get_contents($this->storePath);
        if (! is_string($raw) || trim($raw) === '') {
            return ['next_seq' => 1, 'incidents' => []];
        }
        $data = json_decode($raw, true);
        if (! is_array($data)) {
            return ['next_seq' => 1, 'incidents' => []];
        }

        return [
            'next_seq' => max(1, (int) ($data['next_seq'] ?? 1)),
            'incidents' => is_array($data['incidents'] ?? null) ? array_values(array_filter($data['incidents'], 'is_array')) : [],
        ];
    }

    /**
     * 6.1: Network-Wide Topology-Aware Alert Storm Correlation & Downstream Symptom Suppression.
     *
     * Collapses N simultaneous alerts across M switches into 1 correlated root-cause incident,
     * identifying the shared upstream root-cause candidate, suppressing downstream symptom alerts,
     * and attaching multi-source corroborating evidence (LibreNMS, Graylog, Nautobot, Oxidized, MTR).
     *
     * @param array<int, array<string, mixed>> $alerts
     * @param array<int, array{local_device_id: int, remote_device_id: int}> $topologyEdges
     * @param array<string, string> $multiSourceEvidence e.g. ['librenms' => '...', 'graylog' => '...', 'nautobot' => '...', 'oxidized' => '...', 'mtr' => '...']
     * @return array<string, mixed>
     */
    public static function correlateAlertStorm(
        array $alerts,
        array $topologyEdges = [],
        array $multiSourceEvidence = []
    ): array {
        $deviceAlerts = [];
        $hostById = [];
        $siteCounts = [];

        foreach ($alerts as $a) {
            $did = (int) ($a['device_id'] ?? 0);
            if ($did <= 0) {
                continue;
            }
            $deviceAlerts[$did][] = $a;
            $hostById[$did] = (string) ($a['hostname'] ?? ('device_'.$did));
            $loc = trim((string) ($a['location'] ?? ''));
            if ($loc !== '') {
                $siteCounts[$loc] = ($siteCounts[$loc] ?? 0) + 1;
            }
        }

        // Compute degree of affected neighbors for each device in the alert storm
        $affectedSet = array_fill_keys(array_keys($deviceAlerts), true);
        $affectedDegree = array_fill_keys(array_keys($deviceAlerts), 0);
        foreach ($topologyEdges as $edge) {
            $u = (int) ($edge['local_device_id'] ?? 0);
            $v = (int) ($edge['remote_device_id'] ?? 0);
            if (isset($affectedSet[$u]) && isset($affectedSet[$v]) && $u !== $v) {
                $affectedDegree[$u]++;
                $affectedDegree[$v]++;
            }
        }

        arsort($affectedDegree, SORT_NUMERIC);
        $rootDeviceId = (int) (array_key_first($affectedDegree) ?? 0);
        $rootHost = $hostById[$rootDeviceId] ?? 'unknown';
        $downstreamIds = array_values(array_filter(array_keys($deviceAlerts), static fn (int $d): bool => $d !== $rootDeviceId));

        $suppressedCount = 0;
        foreach ($downstreamIds as $did) {
            $suppressedCount += count($deviceAlerts[$did] ?? []);
        }

        arsort($siteCounts, SORT_NUMERIC);
        $affectedSite = (string) (array_key_first($siteCounts) ?? 'multi-site');

        $evidenceList = [];
        foreach ($multiSourceEvidence as $src => $summary) {
            if (trim($summary) !== '') {
                $evidenceList[] = ['source' => strtolower($src), 'summary' => trim($summary)];
            }
        }

        return [
            'device_alerts_count' => count($alerts),
            'affected_switches_count' => count($deviceAlerts),
            'likely_incidents_count' => $deviceAlerts === [] ? 0 : 1,
            'root_cause_candidate' => [
                'device_id' => $rootDeviceId,
                'hostname' => $rootHost,
                'affected_neighbors' => $affectedDegree[$rootDeviceId] ?? 0,
            ],
            'affected_site' => $affectedSite,
            'downstream_switches_count' => count($downstreamIds),
            'suppressed_symptom_alerts' => $suppressedCount,
            'supporting_evidence_sources' => count($evidenceList),
            'supporting_evidence' => $evidenceList,
        ];
    }
}
