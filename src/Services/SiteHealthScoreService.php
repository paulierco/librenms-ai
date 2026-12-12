<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Unified Operational Site Health Score Engine & Statistical Baseline Anomaly Detector (v2.26.0).
 *
 * Harmonized with `librenms-ops-hub` (`SiteHealthScorer`) so AI investigations and Ops Hub
 * ALWAYS agree on the exact same operational site health score and status:
 *
 * Core principles (6.1 #1 & #2):
 *   1. Missing information is NEVER scored as healthy infrastructure:
 *        - Planned maintenance (`in_maintenance: true`) -> `status = 'maintenance'`, `score = null`
 *        - Entire site stale (`stale: true`)            -> `status = 'unknown'`, `score = null`
 *        - 0 measured dimensions                        -> `status = 'unknown'`, `score = null`, `coverage_pct = 0.0`
 *        - Limited coverage (<50% weight measured)      -> `status = 'partial_assessment'` (score normalized over measured dimensions only)
 *        - Sufficient coverage (>=50% weight measured)  -> `status = 'healthy' | 'degraded' | 'critical'`
 *   2. Uses Ops Hub's exact 7 canonical operational weights (`core_dist_availability: 35`,
 *      `access_availability: 20`, `alerts: 20`, `uplink_health: 10`, `resource_health: 5`,
 *      `backup_compliance: 5`, `data_freshness: 5`) and delegates directly to Ops Hub's
 *      `SiteHealthScorer::evaluate()` when installed and raw Ops Hub metrics are provided.
 *   3. Optional LAN diagnostic sub-scores (`optical_degradation`, `stp_topology_changes`,
 *      `lacp_member_failures`, `nac_auth_failures`, `switch_redundancy`, `interface_errors`,
 *      `uplink_utilization`) are returned separately so the AI can explain root causes
 *      without diverging from Ops Hub's canonical score.
 */
final class SiteHealthScoreService
{
    public const STATUS_HEALTHY = 'healthy';
    public const STATUS_DEGRADED = 'degraded';
    public const STATUS_CRITICAL = 'critical';
    public const STATUS_PARTIAL = 'partial_assessment';
    public const STATUS_UNKNOWN = 'unknown';
    public const STATUS_MAINTENANCE = 'maintenance';

    /**
     * Canonical operational site health weights — identical to `LibreNMS\Plugins\OpsHub\Services\SiteHealthScorer`.
     *
     * @var array<string, int>
     */
    public const DEFAULT_WEIGHTS = [
        'core_dist_availability' => 35,
        'access_availability' => 20,
        'alerts' => 20,
        'uplink_health' => 10,
        'resource_health' => 5,
        'backup_compliance' => 5,
        'data_freshness' => 5,
    ];

    /** Optional LAN diagnostic sub-score keys (reported separately from the canonical Ops Hub score). */
    public const DIAGNOSTIC_SUBSCORES = [
        'switch_redundancy',
        'interface_errors',
        'uplink_utilization',
        'optical_degradation',
        'stp_topology_changes',
        'lacp_member_failures',
        'nac_auth_failures',
    ];

    /** Minimum percentage of total weight that must be measured before issuing a full healthy/degraded/critical verdict. */
    private const MIN_FULL_COVERAGE_PCT = 50.0;

    /**
     * Computes a unified, coverage-aware site health score aligned with Ops Hub.
     *
     * @param array<string, mixed> $metrics Penalty ratios in [0.0, 1.0] per canonical dimension (or raw Ops Hub metrics
     *   such as `devices_monitored`, plus optional `in_maintenance`, `stale`, and diagnostic sub-score ratios).
     * @param array<string, int|float> $customWeights Optional custom weight overrides
     * @return array{
     *   site: string,
     *   score: ?int,
     *   status: string,
     *   provider: string,
     *   coverage_pct: float,
     *   available_dimensions: array<int, string>,
     *   unavailable_dimensions: array<int, string>,
     *   drivers: array<int, array{factor: string, penalty: float, ratio: float}>,
     *   diagnostic_subscores: array<string, float>
     * }
     */
    public static function scoreSite(string $siteName, array $metrics, array $customWeights = []): array
    {
        // 1. Delegate directly to Ops Hub's SiteHealthScorer when installed and raw Ops Hub metrics are passed
        if (
            (isset($metrics['devices_monitored']) || isset($metrics['devices_total']))
            && class_exists('LibreNMS\\Plugins\\OpsHub\\Services\\SiteHealthScorer')
        ) {
            /** @var array<string, mixed> $opsRes */
            $opsRes = \LibreNMS\Plugins\OpsHub\Services\SiteHealthScorer::evaluate($metrics, $customWeights);
            $avail = [];
            $unavail = [];
            foreach ((array) ($opsRes['dimensions'] ?? []) as $dim) {
                $f = (string) ($dim['factor'] ?? '');
                if ($f === '') {
                    continue;
                }
                if (($dim['pct'] ?? null) === null) {
                    $unavail[] = $f;
                } else {
                    $avail[] = $f;
                }
            }
            $totalDims = count($avail) + count($unavail);
            $covPct = $totalDims > 0 ? round((count($avail) / $totalDims) * 100.0, 1) : 0.0;

            return [
                'site' => $siteName,
                'score' => isset($opsRes['score']) && is_numeric($opsRes['score']) ? (int) $opsRes['score'] : null,
                'status' => (string) ($opsRes['status'] ?? self::STATUS_UNKNOWN),
                'provider' => 'plugin:librenms-ops-hub',
                'coverage_pct' => $covPct,
                'available_dimensions' => $avail,
                'unavailable_dimensions' => $unavail,
                'drivers' => (array) ($opsRes['drivers'] ?? []),
                'diagnostic_subscores' => self::extractDiagnosticSubscores($metrics),
            ];
        }

        $weights = array_merge(self::DEFAULT_WEIGHTS, $customWeights);
        $allDimensionKeys = array_keys($weights);
        $diagSubscores = self::extractDiagnosticSubscores($metrics);

        // 2. Explicit operational overrides: planned maintenance or entire site stale
        if (! empty($metrics['in_maintenance']) || ! empty($metrics['maintenance'])) {
            return [
                'site' => $siteName,
                'score' => null,
                'status' => self::STATUS_MAINTENANCE,
                'provider' => 'native_ai',
                'coverage_pct' => 0.0,
                'available_dimensions' => [],
                'unavailable_dimensions' => $allDimensionKeys,
                'drivers' => [],
                'diagnostic_subscores' => $diagSubscores,
            ];
        }

        if (! empty($metrics['stale'])) {
            return [
                'site' => $siteName,
                'score' => null,
                'status' => self::STATUS_UNKNOWN,
                'provider' => 'native_ai',
                'coverage_pct' => 0.0,
                'available_dimensions' => [],
                'unavailable_dimensions' => $allDimensionKeys,
                'drivers' => [],
                'diagnostic_subscores' => $diagSubscores,
            ];
        }

        // 3. Map legacy metric aliases onto the canonical Ops Hub dimensions
        $normalized = self::normalizeMetricAliases($metrics);

        $totalWeight = max(1.0, (float) array_sum($weights));
        $measuredWeight = 0.0;
        $availableDims = [];
        $unavailableDims = [];
        $rawPenalties = [];

        foreach ($weights as $factor => $w) {
            if (array_key_exists($factor, $normalized) && is_numeric($normalized[$factor])) {
                $ratio = max(0.0, min(1.0, (float) $normalized[$factor]));
                $availableDims[] = $factor;
                $measuredWeight += (float) $w;
                $rawPenalties[$factor] = ['weight' => (float) $w, 'ratio' => $ratio];
            } else {
                $unavailableDims[] = $factor;
            }
        }

        $coveragePct = round(($measuredWeight / $totalWeight) * 100.0, 1);

        // 4. P0 Fix (6.1 #1): 0 available measurements -> Unknown (score = null), NEVER 100/100 Healthy!
        if ($availableDims === [] || $measuredWeight <= 0.0) {
            return [
                'site' => $siteName,
                'score' => null,
                'status' => self::STATUS_UNKNOWN,
                'provider' => 'native_ai',
                'coverage_pct' => 0.0,
                'available_dimensions' => [],
                'unavailable_dimensions' => $unavailableDims,
                'drivers' => [],
                'diagnostic_subscores' => $diagSubscores,
            ];
        }

        // 5. Compute penalty strictly over measured weight so missing metrics never artificially inflate health
        $totalPenalty = 0.0;
        $drivers = [];
        foreach ($rawPenalties as $factor => $info) {
            $normWeight = ($info['weight'] / $measuredWeight) * 100.0;
            $penalty = round($normWeight * $info['ratio'], 2);
            $totalPenalty += $penalty;
            if ($penalty > 0.0) {
                $drivers[] = [
                    'factor' => $factor,
                    'penalty' => $penalty,
                    'ratio' => round($info['ratio'], 3),
                ];
            }
        }

        usort($drivers, static fn (array $a, array $b): int => $b['penalty'] <=> $a['penalty']);
        $score = max(0, min(100, (int) round(100.0 - $totalPenalty)));

        // Limited coverage -> partial_assessment instead of falsely declaring Healthy
        if ($coveragePct < self::MIN_FULL_COVERAGE_PCT) {
            $status = self::STATUS_PARTIAL;
        } else {
            $status = $score >= 85 ? self::STATUS_HEALTHY : ($score >= 60 ? self::STATUS_DEGRADED : self::STATUS_CRITICAL);
        }

        return [
            'site' => $siteName,
            'score' => $score,
            'status' => $status,
            'provider' => 'native_ai',
            'coverage_pct' => $coveragePct,
            'available_dimensions' => $availableDims,
            'unavailable_dimensions' => $unavailableDims,
            'drivers' => $drivers,
            'diagnostic_subscores' => $diagSubscores,
        ];
    }

    /**
     * Aggregates site scores across an entire multi-site fleet (e.g. 600 locations).
     *
     * @param array<int, array{site: string, metrics: array<string, mixed>}> $sites
     * @param array<string, int|float> $customWeights
     * @return array{
     *   total_sites: int,
     *   healthy: int,
     *   degraded: int,
     *   critical: int,
     *   partial_assessment: int,
     *   unknown: int,
     *   maintenance: int,
     *   fleet_avg_score: ?float,
     *   worst_sites: array<int, array<string, mixed>>,
     *   all_sites: array<int, array<string, mixed>>
     * }
     */
    public static function scoreFleet(array $sites, array $customWeights = [], int $topWorst = 20): array
    {
        $scored = [];
        $healthy = 0;
        $degraded = 0;
        $critical = 0;
        $partial = 0;
        $unknown = 0;
        $maintenance = 0;
        $sum = 0;
        $numericCount = 0;

        foreach ($sites as $s) {
            $res = self::scoreSite((string) ($s['site'] ?? 'unknown'), (array) ($s['metrics'] ?? []), $customWeights);
            $scored[] = $res;
            if ($res['score'] !== null) {
                $sum += $res['score'];
                $numericCount++;
            }
            match ($res['status']) {
                self::STATUS_HEALTHY => $healthy++,
                self::STATUS_DEGRADED => $degraded++,
                self::STATUS_CRITICAL => $critical++,
                self::STATUS_PARTIAL => $partial++,
                self::STATUS_MAINTENANCE => $maintenance++,
                default => $unknown++,
            };
        }

        // Sort worst-first (numeric scores ascending, unknown/maintenance after critical/degraded)
        usort($scored, static function (array $a, array $b): int {
            $sa = $a['score'] ?? 999;
            $sb = $b['score'] ?? 999;

            return $sa <=> $sb;
        });

        return [
            'total_sites' => count($scored),
            'healthy' => $healthy,
            'degraded' => $degraded,
            'critical' => $critical,
            'partial_assessment' => $partial,
            'unknown' => $unknown,
            'maintenance' => $maintenance,
            'fleet_avg_score' => $numericCount > 0 ? round($sum / $numericCount, 1) : null,
            'worst_sites' => array_slice($scored, 0, max(1, $topWorst)),
            'all_sites' => $scored,
        ];
    }

    /**
     * Deterministic statistical baseline anomaly detection (Section 6.6).
     * Evaluates whether $currentValue is normal or anomalous relative to $baselineSamples
     * using mean, standard deviation, z-score, and 95th percentile.
     *
     * @param array<int, float|int> $baselineSamples
     * @return array{
     *   metric: string,
     *   current: float,
     *   baseline_mean: float,
     *   baseline_stddev: float,
     *   baseline_p95: float,
     *   z_score: float,
     *   pct_above_baseline: float,
     *   status: string,
     *   anomalous: bool,
     *   summary: string
     * }
     */
    public static function detectBaselineAnomaly(
        array $baselineSamples,
        float $currentValue,
        string $metricName = 'interface_utilization',
        float $zThreshold = 2.5
    ): array {
        $vals = array_values(array_map('floatval', $baselineSamples));
        $n = count($vals);
        if ($n < 3) {
            return [
                'metric' => $metricName,
                'current' => round($currentValue, 3),
                'baseline_mean' => $n > 0 ? round(array_sum($vals) / $n, 3) : 0.0,
                'baseline_stddev' => 0.0,
                'baseline_p95' => $n > 0 ? round(max($vals), 3) : 0.0,
                'z_score' => 0.0,
                'pct_above_baseline' => 0.0,
                'status' => 'insufficient_baseline',
                'anomalous' => false,
                'summary' => "Insufficient historical baseline samples ({$n} < 3) for {$metricName}.",
            ];
        }

        $mean = array_sum($vals) / $n;
        $varSum = 0.0;
        foreach ($vals as $v) {
            $varSum += ($v - $mean) ** 2;
        }
        $stddev = sqrt($varSum / $n);

        $sorted = $vals;
        sort($sorted, SORT_NUMERIC);
        $p95Idx = min($n - 1, (int) floor(0.95 * ($n - 1)));
        $p95 = $sorted[$p95Idx];

        $effectiveStd = max($stddev, abs($mean) * 0.05, 0.01);
        $zScore = ($currentValue - $mean) / $effectiveStd;
        $pctDelta = abs($mean) > 0.0001 ? (($currentValue - $mean) / abs($mean)) * 100.0 : 0.0;

        $anomalous = abs($zScore) >= $zThreshold;
        $elevated = ! $anomalous && abs($zScore) >= ($zThreshold * 0.6);
        $status = $anomalous ? 'anomalous' : ($elevated ? 'elevated' : 'normal');

        $summary = sprintf(
            '%s=%.2f vs baseline mean=%.2f (p95=%.2f, z=%.2f, %+.1f%%) -> %s',
            $metricName,
            $currentValue,
            $mean,
            $p95,
            $zScore,
            $pctDelta,
            strtoupper($status)
        );

        return [
            'metric' => $metricName,
            'current' => round($currentValue, 3),
            'baseline_mean' => round($mean, 3),
            'baseline_stddev' => round($stddev, 3),
            'baseline_p95' => round($p95, 3),
            'z_score' => round($zScore, 2),
            'pct_above_baseline' => round($pctDelta, 1),
            'status' => $status,
            'anomalous' => $anomalous,
            'summary' => $summary,
        ];
    }

    /**
     * Maps legacy AI metric names onto Ops Hub's canonical 7 operational dimensions.
     *
     * @param array<string, mixed> $metrics
     * @return array<string, mixed>
     */
    private static function normalizeMetricAliases(array $metrics): array
    {
        $out = $metrics;

        if (! array_key_exists('core_dist_availability', $out) && array_key_exists('device_availability', $out)) {
            $out['core_dist_availability'] = $out['device_availability'];
        }
        if (! array_key_exists('access_availability', $out) && array_key_exists('device_availability', $out)) {
            $out['access_availability'] = $out['device_availability'];
        }
        if (! array_key_exists('backup_compliance', $out) && array_key_exists('config_compliance', $out)) {
            $out['backup_compliance'] = $out['config_compliance'];
        }
        if (! array_key_exists('data_freshness', $out) && array_key_exists('polling_freshness', $out)) {
            $out['data_freshness'] = $out['polling_freshness'];
        }
        if (! array_key_exists('uplink_health', $out)) {
            $uplinkCandidates = [];
            foreach (['uplink_utilization', 'interface_errors', 'optical_degradation', 'lacp_member_failures'] as $k) {
                if (array_key_exists($k, $out) && is_numeric($out[$k])) {
                    $uplinkCandidates[] = (float) $out[$k];
                }
            }
            if ($uplinkCandidates !== []) {
                $out['uplink_health'] = max($uplinkCandidates);
            }
        }

        return $out;
    }

    /**
     * Extracts optional LAN diagnostic sub-scores (reported alongside the shared operational score).
     *
     * @param array<string, mixed> $metrics
     * @return array<string, float>
     */
    private static function extractDiagnosticSubscores(array $metrics): array
    {
        $sub = [];
        foreach (self::DIAGNOSTIC_SUBSCORES as $key) {
            if (array_key_exists($key, $metrics) && is_numeric($metrics[$key])) {
                $sub[$key] = round(max(0.0, min(1.0, (float) $metrics[$key])), 3);
            }
        }

        return $sub;
    }
}
