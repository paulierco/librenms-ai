<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Models\Device;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Proactive Network Health Dashboard Aggregator (v2.22.0 — Section 13).
 *
 * Unifies optical degradation, Oxidized config drift, suspected L2 loops, unstable NAC ports,
 * aging/legacy hardware, correlated `INC-AI` incidents, scheduled jobs, and the Autonomous Feed
 * into a single actionable NOC dashboard with 1-click recommended investigations.
 */
final class ProactiveHealthService
{
    /** @param array<int, int>|null $allowedDeviceIds */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
    ) {
    }

    public static function forUser(mixed $user): self
    {
        if ($user === null || SettingsStore::isAdminUser($user)) {
            return new self(null);
        }
        if (method_exists($user, 'hasGlobalRead') && $user->hasGlobalRead()) {
            return new self(null);
        }
        if (class_exists(Device::class)) {
            try {
                $ids = Device::hasAccess($user)->pluck('device_id')->map(static fn ($v) => (int) $v)->all();

                return new self($ids);
            } catch (Throwable) {
                return new self([]);
            }
        }

        return new self(null);
    }

    /**
     * Collects all 6 Proactive LAN Health KPIs, recommended investigations, recent Auto Feed items,
     * and scheduled automations (TTL-cached 60s for 10,000+ device fleets).
     *
     * @return array<string, mixed>
     */
    public function snapshot(bool $forceRefresh = false): array
    {
        $scopeKey = $this->allowedDeviceIds === null ? 'all' : md5(implode(',', $this->allowedDeviceIds));
        $cacheKey = 'proactive_health_dashboard_'.$scopeKey;

        $compute = function (): array {
            EnterpriseDbGuard::applyQueryTimeout(10);

            $degradingOptics = $this->countDegradingOptics();
            $configDrift = $this->countConfigDrift();
            $suspectedLoops = $this->countSuspectedLoops();
            $unstableNac = $this->countUnstableNac();
            $agingHardware = $this->countAgingHardware();

            $incEngine = new IncidentEngineService($this->allowedDeviceIds);
            $incSummary = $incEngine->syncFromLibreNms(['status' => 'open', 'limit' => 15]);
            $openIncidents = (int) ($incSummary['open_count'] ?? 0);

            $kpis = [
                'degrading_optical_links' => $degradingOptics,
                'configuration_drift' => $configDrift,
                'suspected_network_loops' => $suspectedLoops,
                'unstable_nac_ports' => $unstableNac,
                'aging_hardware' => $agingHardware,
                'correlated_incidents' => $openIncidents,
            ];

            $recommended = self::buildRecommendedInvestigations($kpis, (array) ($incSummary['incidents'] ?? []));
            $feedItems = (new AutonomousFeedStore())->listItems(12);
            $schedules = (new ScheduledJobStore())->listAll();

            return [
                'generated_at' => gmdate('c'),
                'kpis' => $kpis,
                'recommended_investigations' => $recommended,
                'open_incidents' => array_slice((array) ($incSummary['incidents'] ?? []), 0, 8),
                'auto_feed' => $feedItems,
                'scheduled_jobs' => array_slice($schedules, 0, 10),
            ];
        };

        return $forceRefresh ? $compute() : EnterpriseDbGuard::remember($cacheKey, 60, $compute);
    }

    /**
     * Pure-PHP deterministic prioritizer for Recommended Investigations (unit-testable).
     *
     * @param array<string, int> $kpis
     * @param array<int, array<string, mixed>> $openIncidents
     * @return array<int, array{severity: string, title: string, prompt: string, runbook: string}>
     */
    public static function buildRecommendedInvestigations(array $kpis, array $openIncidents = []): array
    {
        $recs = [];

        if (($kpis['suspected_network_loops'] ?? 0) > 0) {
            $recs[] = [
                'severity' => 'Critical',
                'title' => sprintf('Possible Layer 2 loop or broadcast storm (%d switch(es) flagged)', (int) $kpis['suspected_network_loops']),
                'prompt' => '/broadcast-storm Investigate the suspected Layer 2 loop and rank the probable initiating port(s).',
                'runbook' => '/broadcast-storm',
            ];
        }

        foreach (array_slice($openIncidents, 0, 2) as $inc) {
            $recs[] = [
                'severity' => strtolower((string) ($inc['severity'] ?? '')) === 'critical' ? 'Critical' : 'High',
                'title' => sprintf('[%s] %s (%d devices)', (string) ($inc['incident_id'] ?? 'INC-AI'), (string) ($inc['title'] ?? 'Active Incident'), (int) ($inc['affected_devices_count'] ?? 0)),
                'prompt' => 'Investigate persistent incident '.(string) ($inc['incident_id'] ?? '').' and verify root cause & recovery plan.',
                'runbook' => '/incidents',
            ];
        }

        if (($kpis['degrading_optical_links'] ?? 0) > 0) {
            $recs[] = [
                'severity' => 'High',
                'title' => sprintf('Optical degradation or low margin on %d transceiver link(s)', (int) $kpis['degrading_optical_links']),
                'prompt' => '/optics-health Analyze degrading optical links, days-to-threshold forecast, and bidirectional fiber asymmetry.',
                'runbook' => '/optics-health',
            ];
        }

        if (($kpis['unstable_nac_ports'] ?? 0) > 0) {
            $recs[] = [
                'severity' => 'High',
                'title' => sprintf('Increasing NAC / 802.1X authentication failures (%d unstable port(s))', (int) $kpis['unstable_nac_ports']),
                'prompt' => '/endpoint-diagnose Audit unstable NAC / 802.1X ports with failed authentication or fallback VLAN assignments.',
                'runbook' => '/endpoint-diagnose',
            ];
        }

        if (($kpis['configuration_drift'] ?? 0) > 0) {
            $recs[] = [
                'severity' => 'Medium',
                'title' => sprintf('Configuration drift or recent config changes on %d device(s)', (int) $kpis['configuration_drift']),
                'prompt' => '/drift-audit Audit configuration drift against our Golden Baseline and highlight recent Oxidized changes.',
                'runbook' => '/drift-audit',
            ];
        }

        if (($kpis['aging_hardware'] ?? 0) > 0) {
            $recs[] = [
                'severity' => 'Medium',
                'title' => sprintf('Legacy / aging hardware lifecycle review (%d device(s) on AOS6/legacy platforms)', (int) $kpis['aging_hardware']),
                'prompt' => '/security-audit List legacy/aging hardware platforms and prioritize firmware or hardware replacement.',
                'runbook' => '/security-audit',
            ];
        }

        return array_slice($recs, 0, 8);
    }

    private function countDegradingOptics(): int
    {
        if (! EnterpriseDbGuard::hasTable('sensors')) {
            return 0;
        }
        try {
            $qb = DB::table('sensors')
                ->where('sensor_class', 'dbm')
                ->whereNotNull('sensor_limit_low_warn')
                ->whereRaw('sensor_current <= (sensor_limit_low_warn + 2.0)')
                ->where('sensor_current', '>', -40.0);
            $this->scopeByDevice($qb, 'device_id');

            return (int) $qb->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function countConfigDrift(): int
    {
        if (! EnterpriseDbGuard::hasTable('eventlog')) {
            return 0;
        }
        try {
            $since = gmdate('Y-m-d H:i:s', time() - (7 * 86400));
            $qb = DB::table('eventlog')
                ->where('datetime', '>=', $since)
                ->where(static function ($w): void {
                    $w->where('message', 'like', '%config%changed%')
                        ->orWhere('message', 'like', '%oxidized%');
                });
            $this->scopeByDevice($qb, 'device_id');

            return (int) $qb->distinct('device_id')->count('device_id');
        } catch (Throwable) {
            return 0;
        }
    }

    private function countSuspectedLoops(): int
    {
        if (! EnterpriseDbGuard::hasTable('syslog')) {
            return 0;
        }
        try {
            $since = gmdate('Y-m-d H:i:s', time() - (6 * 3600));
            $qb = DB::table('syslog')
                ->where('timestamp', '>=', $since)
                ->where(static function ($w): void {
                    $w->where('msg', 'like', '%loop%')
                        ->orWhere('msg', 'like', '%storm%')
                        ->orWhere('msg', 'like', '%MAC_MOVE%')
                        ->orWhere('msg', 'like', '%flap%');
                });
            $this->scopeByDevice($qb, 'device_id');

            return (int) $qb->distinct('device_id')->count('device_id');
        } catch (Throwable) {
            return 0;
        }
    }

    private function countUnstableNac(): int
    {
        if (! EnterpriseDbGuard::hasTable('ports_nac')) {
            return 0;
        }
        try {
            $qb = DB::table('ports_nac')
                ->where(static function ($w): void {
                    $w->where('authc_status', 'like', '%fail%')
                        ->orWhere('authc_status', 'like', '%reject%')
                        ->orWhere('authz_status', 'like', '%unauth%');
                });
            $this->scopeByDevice($qb, 'device_id');

            return (int) $qb->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function countAgingHardware(): int
    {
        if (! EnterpriseDbGuard::hasTable('devices')) {
            return 0;
        }
        try {
            $qb = DB::table('devices')
                ->where('disabled', 0)
                ->where(static function ($w): void {
                    $w->where('os', 'like', '%aos6%')
                        ->orWhere('hardware', 'like', '%6450%')
                        ->orWhere('hardware', 'like', '%6850%')
                        ->orWhere('hardware', 'like', '%6250%')
                        ->orWhere('hardware', 'like', '%2960%')
                        ->orWhere('hardware', 'like', '%3750%');
                });
            $this->scopeByDevice($qb, 'device_id');

            return (int) $qb->count();
        } catch (Throwable) {
            return 0;
        }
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
