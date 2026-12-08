<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Deterministic Site Health Score Engine & Statistical Baseline Anomaly Detector (v2.24.0 — Sections 6.2 & 6.6).
 *
 * 1. Site Health Score (6.2):
 *    Computes a deterministic, configurable 0–100 health score for each site (designed for 600+ sites)
 *    across 10 weighted operational factors, classifying each site as Healthy (>=85), Degraded (60–84),
 *    or Critical (<60) and returning exact penalty drivers so the LLM can explain *why* a score changed.
 *
 * 2. Historical Baseline & Anomaly Detection (6.6):
 *    Pure-PHP statistical z-score + p95 baseline detector so the system knows whether 75% interface
 *    utilization (or CRC/optical/STP/NAC/CPU/broadcast rate) is normal or anomalous for THAT entity
 *    without asking an LLM to do statistical math.
 */
final class SiteHealthScoreService
{
    /** Default configurable weights across the 10 site health dimensions (sum = 100). */
    public const DEFAULT_WEIGHTS = [
        'device_availability' => 20,
        'switch_redundancy' => 10,
        'interface_errors' => 10,
        'uplink_utilization' => 10,
        'optical_degradation' => 10,
        'stp_topology_changes' => 10,
        'lacp_member_failures' => 10,
        'nac_auth_failures' => 8,
        'config_compliance' => 6,
        'polling_freshness' => 6,
    ];

    /**
     * Computes a deterministic 0–100 health score for a single site.
     *
     * @param array<string, float|int> $metrics Penalty ratios in [0.0, 1.0] per dimension (0.0 = healthy, 1.0 = worst)
     * @param array<string, int|float> $customWeights Optional custom weight overrides
     * @return array{site: string, score: int, status: string, drivers: array<int, array{factor: string, penalty: float, ratio: float}>}
     */
    public static function scoreSite(string $siteName, array $metrics, array $customWeights = []): array
    {
        $weights = array_merge(self::DEFAULT_WEIGHTS, $customWeights);
        $totalWeight = max(1.0, (float) array_sum($weights));

        $totalPenalty = 0.0;
        $drivers = [];

        foreach ($weights as $factor => $w) {
            $weightNorm = ((float) $w / $totalWeight) * 100.0;
            $ratio = max(0.0, min(1.0, (float) ($metrics[$factor] ?? 0.0)));
            $penalty = round($weightNorm * $ratio, 2);
            $totalPenalty += $penalty;
            if ($penalty > 0.0) {
                $drivers[] = [
                    'factor' => $factor,
                    'penalty' => $penalty,
                    'ratio' => round($ratio, 3),
                ];
            }
        }

        usort($drivers, static fn (array $a, array $b): int => $b['penalty'] <=> $a['penalty']);
        $score = max(0, min(100, (int) round(100.0 - $totalPenalty)));

        $status = $score >= 85 ? 'healthy' : ($score >= 60 ? 'degraded' : 'critical');

        return [
            'site' => $siteName,
            'score' => $score,
            'status' => $status,
            'drivers' => $drivers,
        ];
    }

    /**
     * Aggregates site scores across an entire multi-site fleet (e.g. 600 locations).
     *
     * @param array<int, array{site: string, metrics: array<string, float|int>}> $sites
     * @param array<string, int|float> $customWeights
     * @return array{
     *   total_sites: int,
     *   healthy: int,
     *   degraded: int,
     *   critical: int,
     *   fleet_avg_score: float,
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
        $sum = 0;

        foreach ($sites as $s) {
            $res = self::scoreSite((string) ($s['site'] ?? 'unknown'), (array) ($s['metrics'] ?? []), $customWeights);
            $scored[] = $res;
            $sum += $res['score'];
            if ($res['status'] === 'healthy') {
                $healthy++;
            } elseif ($res['status'] === 'degraded') {
                $degraded++;
            } else {
                $critical++;
            }
        }

        usort($scored, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);
        $total = count($scored);

        return [
            'total_sites' => $total,
            'healthy' => $healthy,
            'degraded' => $degraded,
            'critical' => $critical,
            'fleet_avg_score' => $total > 0 ? round($sum / $total, 1) : 100.0,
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
}
