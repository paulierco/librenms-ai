<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Deterministic Predictive Optical Transceiver Analysis Engine (v2.10.0).
 *
 * Instead of waiting for a static optical power threshold alert, identifies:
 *   1. Gradually deteriorating fibers (OLS linear regression slope & days-to-threshold forecast)
 *   2. Intermittent optical fluctuations (spread, residual stddev, and step-jump spikes)
 *   3. Differences between both sides of a fiber link (bidirectional TX->RX attenuation asymmetry via LLDP/CDP)
 *   4. Temperature-related degradation (transceiver temperature correlated with optical power)
 *   5. Increasing CRC/interface error deltas correlated with optical degradation
 *
 * Strictly read-only, RBAC-scoped, and uses safe array-form proc_open (zero shell interpolation)
 * when reading optional LibreNMS RRD time series.
 */
final class OpticalAnalysisService
{
    /** @param array<int, int>|null $allowedDeviceIds */
    public function __construct(
        private readonly ?array $allowedDeviceIds = null,
    ) {
    }

    /**
     * Pure-PHP deterministic time-series analyzer for optical dBm readings.
     *
     * @param array<int, array{ts: int, value: float}> $points Chronological (timestamp, dBm) samples
     * @param float|null $warnLow Optional low warning threshold in dBm (e.g. -16.0)
     * @param float|null $critLow Optional low critical threshold in dBm (e.g. -20.0)
     * @return array<string, mixed>
     */
    public static function analyzeTimeSeries(array $points, ?float $warnLow = null, ?float $critLow = null): array
    {
        // Filter valid numeric optical readings (ignore bogus/disconnected <= -40 dBm or NaN)
        $clean = [];
        foreach ($points as $p) {
            if (! isset($p['ts'], $p['value']) || ! is_numeric($p['ts']) || ! is_numeric($p['value'])) {
                continue;
            }
            $val = (float) $p['value'];
            if (! is_finite($val) || $val <= -40.0 || $val > 20.0) {
                continue;
            }
            $clean[] = ['ts' => (int) $p['ts'], 'value' => $val];
        }

        usort($clean, static fn (array $a, array $b): int => $a['ts'] <=> $b['ts']);
        $n = count($clean);
        if ($n < 2) {
            return [
                'sample_count' => $n,
                'has_trend' => false,
                'slope_db_per_day' => null,
                'total_change_db' => null,
                'min_dbm' => $n === 1 ? round($clean[0]['value'], 2) : null,
                'max_dbm' => $n === 1 ? round($clean[0]['value'], 2) : null,
                'spread_db' => 0.0,
                'stddev_db' => 0.0,
                'residual_stddev_db' => 0.0,
                'spike_count' => 0,
                'degrading' => false,
                'fluctuating' => false,
                'estimated_days_to_warn' => null,
                'estimated_days_to_crit' => null,
            ];
        }

        $t0 = $clean[0]['ts'];
        $xs = [];
        $ys = [];
        $sumX = 0.0;
        $sumY = 0.0;
        $minV = $clean[0]['value'];
        $maxV = $clean[0]['value'];
        $spikeCount = 0;

        for ($i = 0; $i < $n; $i++) {
            $x = ($clean[$i]['ts'] - $t0) / 86400.0; // days since first sample
            $y = $clean[$i]['value'];
            $xs[] = $x;
            $ys[] = $y;
            $sumX += $x;
            $sumY += $y;
            if ($y < $minV) {
                $minV = $y;
            }
            if ($y > $maxV) {
                $maxV = $y;
            }
            if ($i > 0 && abs($y - $clean[$i - 1]['value']) >= 1.5) {
                $spikeCount++;
            }
        }

        $meanX = $sumX / $n;
        $meanY = $sumY / $n;
        $sxx = 0.0;
        $sxy = 0.0;
        $syy = 0.0;

        for ($i = 0; $i < $n; $i++) {
            $dx = $xs[$i] - $meanX;
            $dy = $ys[$i] - $meanY;
            $sxx += $dx * $dx;
            $sxy += $dx * $dy;
            $syy += $dy * $dy;
        }

        $spanDays = max(0.0, $xs[$n - 1] - $xs[0]);
        $slope = ($sxx > 1e-9 && $spanDays >= 0.25) ? ($sxy / $sxx) : 0.0;
        $intercept = $meanY - ($slope * $meanX);

        // Residual standard deviation (variation around the linear trend line)
        $resSumSq = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $pred = $intercept + ($slope * $xs[$i]);
            $err = $ys[$i] - $pred;
            $resSumSq += $err * $err;
        }

        $stddev = sqrt($syy / $n);
        $residualStddev = sqrt($resSumSq / $n);
        $spread = $maxV - $minV;
        $totalChange = $ys[$n - 1] - $ys[0];
        $latest = $ys[$n - 1];

        // Gradual deterioration: sustained negative slope and meaningful cumulative drop
        $degrading = ($slope <= -0.05 && $totalChange <= -1.0)
            || ($slope <= -0.15 && $totalChange <= -0.75);

        // Intermittent fluctuation: wide spread/stddev around trend OR repeated step spikes
        $fluctuating = ($residualStddev >= 0.7)
            || ($spikeCount >= 2)
            || ($spread >= 2.5 && ! $degrading);

        $daysToWarn = null;
        if ($warnLow !== null && $slope <= -0.02) {
            if ($latest <= $warnLow) {
                $daysToWarn = 0.0;
            } else {
                $daysToWarn = round(($latest - $warnLow) / abs($slope), 1);
            }
        }

        $daysToCrit = null;
        if ($critLow !== null && $slope <= -0.02) {
            if ($latest <= $critLow) {
                $daysToCrit = 0.0;
            } else {
                $daysToCrit = round(($latest - $critLow) / abs($slope), 1);
            }
        }

        return [
            'sample_count' => $n,
            'span_days' => round($spanDays, 1),
            'has_trend' => true,
            'start_dbm' => round($ys[0], 2),
            'end_dbm' => round($latest, 2),
            'slope_db_per_day' => round($slope, 4),
            'total_change_db' => round($totalChange, 2),
            'min_dbm' => round($minV, 2),
            'max_dbm' => round($maxV, 2),
            'spread_db' => round($spread, 2),
            'stddev_db' => round($stddev, 3),
            'residual_stddev_db' => round($residualStddev, 3),
            'spike_count' => $spikeCount,
            'degrading' => $degrading,
            'fluctuating' => $fluctuating,
            'estimated_days_to_warn' => $daysToWarn,
            'estimated_days_to_crit' => $daysToCrit,
        ];
    }

    /**
     * Compares both sides of a fiber link (A <-> B) for asymmetric attenuation
     * or excessive one-way optical loss.
     *
     * @return array<string, mixed>
     */
    public static function compareLinkSides(
        ?float $localTxDbm,
        ?float $localRxDbm,
        ?float $remoteTxDbm,
        ?float $remoteRxDbm
    ): array {
        $aToBLoss = ($localTxDbm !== null && $remoteRxDbm !== null)
            ? round($localTxDbm - $remoteRxDbm, 2)
            : null;
        $bToALoss = ($remoteTxDbm !== null && $localRxDbm !== null)
            ? round($remoteTxDbm - $localRxDbm, 2)
            : null;

        $asymmetry = null;
        $worseDirection = null;
        if ($aToBLoss !== null && $bToALoss !== null) {
            $asymmetry = round(abs($aToBLoss - $bToALoss), 2);
            if ($asymmetry >= 1.0) {
                $worseDirection = $aToBLoss > $bToALoss ? 'local_tx_to_remote_rx' : 'remote_tx_to_local_rx';
            }
        } elseif ($localRxDbm !== null && $remoteRxDbm !== null) {
            // Fallback RX-to-RX comparison when TX sensors are absent
            $asymmetry = round(abs($localRxDbm - $remoteRxDbm), 2);
            if ($asymmetry >= 1.0) {
                $worseDirection = $localRxDbm < $remoteRxDbm ? 'remote_to_local_rx_weaker' : 'local_to_remote_rx_weaker';
            }
        }

        $excessiveLoss = ($aToBLoss !== null && $aToBLoss >= 10.0) || ($bToALoss !== null && $bToALoss >= 10.0);
        $flagged = ($asymmetry !== null && $asymmetry >= 3.0) || $excessiveLoss;

        return [
            'local_tx_dbm' => $localTxDbm !== null ? round($localTxDbm, 2) : null,
            'local_rx_dbm' => $localRxDbm !== null ? round($localRxDbm, 2) : null,
            'remote_tx_dbm' => $remoteTxDbm !== null ? round($remoteTxDbm, 2) : null,
            'remote_rx_dbm' => $remoteRxDbm !== null ? round($remoteRxDbm, 2) : null,
            'a_to_b_loss_db' => $aToBLoss,
            'b_to_a_loss_db' => $bToALoss,
            'asymmetry_db' => $asymmetry,
            'worse_direction' => $worseDirection,
            'excessive_loss' => $excessiveLoss,
            'flagged' => $flagged,
        ];
    }

    /**
     * Runs live predictive optical transceiver analysis across the scoped fleet or target device.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function analyze(array $args): array
    {
        $deviceId = ! empty($args['device_id']) ? (int) $args['device_id'] : 0;
        $hostFilter = trim((string) ($args['hostname_contains'] ?? ''));
        $days = max(3, min(90, (int) ($args['days'] ?? 30)));
        $limit = max(5, min(60, (int) ($args['limit'] ?? 25)));
        $includeRrd = array_key_exists('include_rrd', $args) ? (bool) $args['include_rrd'] : true;

        $devQb = DB::table('devices')
            ->select(['device_id', 'hostname', 'sysName', 'os', 'hardware'])
            ->where('disabled', 0)
            ->where('ignore', 0);
        $this->scopeByDevice($devQb, 'device_id');
        if ($deviceId > 0) {
            $devQb->where('device_id', $deviceId);
        }
        if ($hostFilter !== '') {
            $devQb->where('hostname', 'like', '%'.$hostFilter.'%');
        }
        $devices = $devQb->limit(300)->get()->keyBy('device_id');
        if ($devices->isEmpty()) {
            return [
                'source' => 'native_db',
                'devices_scanned' => 0,
                'sensors_scanned' => 0,
                'suspect_transceivers' => [],
                'asymmetric_links' => [],
                'note' => 'No matching devices found in scope.',
            ];
        }

        $devIds = $devices->keys()->map(static fn ($v) => (int) $v)->all();

        // 1. Fetch all optical dBm sensors for scoped devices
        $dbmRows = DB::table('sensors')
            ->select([
                'sensor_id', 'device_id', 'sensor_class', 'sensor_type', 'sensor_index',
                'sensor_descr', 'sensor_current', 'sensor_prev',
                'sensor_limit', 'sensor_limit_warn', 'sensor_limit_low', 'sensor_limit_low_warn',
                'entPhysicalIndex',
            ])
            ->whereIn('device_id', $devIds)
            ->where('sensor_class', 'dbm')
            ->whereNotNull('sensor_current')
            ->where('sensor_current', '>', -40.0)
            ->limit(1500)
            ->get();

        if ($dbmRows->isEmpty()) {
            return [
                'source' => 'native_db',
                'devices_scanned' => count($devIds),
                'sensors_scanned' => 0,
                'suspect_transceivers' => [],
                'asymmetric_links' => [],
                'note' => 'No active optical (dBm) transceiver sensors found for the selected devices.',
            ];
        }

        // 2. Fetch transceiver temperature sensors & active ports for correlation
        $tempByDevice = [];
        $tempRows = DB::table('sensors')
            ->select(['device_id', 'sensor_descr', 'sensor_current', 'sensor_limit', 'sensor_limit_warn', 'entPhysicalIndex'])
            ->whereIn('device_id', $devIds)
            ->where('sensor_class', 'temperature')
            ->whereNotNull('sensor_current')
            ->limit(1500)
            ->get();
        foreach ($tempRows as $t) {
            $tempByDevice[(int) $t->device_id][] = (array) $t;
        }

        $portsByDevice = [];
        $portById = [];
        $portRows = DB::table('ports')
            ->select([
                'port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifOperStatus',
                'ifInErrors', 'ifOutErrors', 'ifInErrors_delta', 'ifOutErrors_delta',
                'ifInDiscards_delta', 'ifOutDiscards_delta',
            ])
            ->whereIn('device_id', $devIds)
            ->where('deleted', 0)
            ->limit(5000)
            ->get();
        foreach ($portRows as $p) {
            $arr = (array) $p;
            $portsByDevice[(int) $p->device_id][] = $arr;
            $portById[(int) $p->port_id] = $arr;
        }

        // 3. Pre-score sensors to decide which ones deserve RRD time-series fetch (bounded to 40)
        $candidates = [];
        $sensorsByPortId = []; // port_id => ['rx' => float, 'tx' => float, 'rx_descr' => string, 'tx_descr' => string]

        foreach ($dbmRows as $s) {
            $dId = (int) $s->device_id;
            $dev = $devices->get($dId);
            if ($dev === null) {
                continue;
            }
            $curr = (float) $s->sensor_current;
            $prev = is_numeric($s->sensor_prev) ? (float) $s->sensor_prev : null;
            $warnLow = is_numeric($s->sensor_limit_low_warn) ? (float) $s->sensor_limit_low_warn : null;
            $critLow = is_numeric($s->sensor_limit_low) ? (float) $s->sensor_limit_low : null;
            $effWarn = $warnLow ?? ($critLow !== null ? $critLow + 3.0 : null);
            $descr = (string) ($s->sensor_descr ?? '');
            $role = self::classifyOpticalRole($descr); // rx | tx | unknown

            $matchedPort = self::matchSensorToPort($descr, $portsByDevice[$dId] ?? []);
            if ($matchedPort !== null) {
                $pid = (int) $matchedPort['port_id'];
                if ($role === 'rx' && ! isset($sensorsByPortId[$pid]['rx'])) {
                    $sensorsByPortId[$pid]['rx'] = $curr;
                    $sensorsByPortId[$pid]['rx_descr'] = $descr;
                } elseif ($role === 'tx' && ! isset($sensorsByPortId[$pid]['tx'])) {
                    $sensorsByPortId[$pid]['tx'] = $curr;
                    $sensorsByPortId[$pid]['tx_descr'] = $descr;
                }
            }

            $matchedTemp = self::matchSensorToTemp($descr, $s->entPhysicalIndex ?? null, $tempByDevice[$dId] ?? []);
            $marginToWarn = $effWarn !== null ? round($curr - $effWarn, 2) : null;
            $marginToCrit = $critLow !== null ? round($curr - $critLow, 2) : null;
            $pollDelta = ($prev !== null && $prev > -40.0) ? round($curr - $prev, 2) : null;

            $preScore = 0;
            if ($role === 'rx') {
                $preScore += 5; // Prioritize RX fibers for RRD trend analysis
            }
            if ($marginToCrit !== null && $marginToCrit <= 2.0) {
                $preScore += 40;
            } elseif ($marginToWarn !== null && $marginToWarn <= 3.5) {
                $preScore += 25;
            } elseif ($curr <= -14.0 && $role !== 'tx') {
                $preScore += 15;
            }
            if ($pollDelta !== null && abs($pollDelta) >= 0.8) {
                $preScore += 20;
            }
            if ($matchedPort !== null && (((int) ($matchedPort['ifInErrors_delta'] ?? 0)) > 0 || ((int) ($matchedPort['ifOutErrors_delta'] ?? 0)) > 0)) {
                $preScore += 30;
            }
            if ($matchedTemp !== null && (float) $matchedTemp['sensor_current'] >= 55.0) {
                $preScore += 20;
            }

            $candidates[] = [
                'sensor' => $s,
                'device' => $dev,
                'role' => $role,
                'current_dbm' => round($curr, 2),
                'prev_dbm' => $prev !== null ? round($prev, 2) : null,
                'poll_delta_db' => $pollDelta,
                'warn_low_dbm' => $warnLow,
                'crit_low_dbm' => $critLow,
                'effective_warn_dbm' => $effWarn,
                'margin_to_warn_db' => $marginToWarn,
                'margin_to_crit_db' => $marginToCrit,
                'port' => $matchedPort,
                'temp' => $matchedTemp,
                'pre_score' => $preScore,
            ];
        }

        usort($candidates, static fn (array $a, array $b): int => $b['pre_score'] <=> $a['pre_score']);

        // 4. Run RRD time-series analysis on top candidates (up to 40) when RRD is locally available
        $rrdDir = $includeRrd ? self::resolveRrdDir() : null;
        $rrdAvailable = $rrdDir !== null && is_dir($rrdDir) && self::rrdtoolAvailable();
        $rrdAnalyzedCount = 0;

        $suspects = [];
        $degradingCount = 0;
        $fluctuatingCount = 0;
        $tempCorrelatedCount = 0;
        $crcCorrelatedCount = 0;

        foreach ($candidates as $idx => $c) {
            /** @var object $s */
            $s = $c['sensor'];
            /** @var object $dev */
            $dev = $c['device'];

            $trend = null;
            if ($rrdAvailable && $idx < 40) {
                $rrdFile = self::findSensorRrdFile(
                    $rrdDir,
                    (string) $dev->hostname,
                    (string) $s->sensor_class,
                    (string) ($s->sensor_type ?? ''),
                    (string) ($s->sensor_index ?? '')
                );
                if ($rrdFile !== null) {
                    $points = self::fetchRrdSeries($rrdFile, $days);
                    if (count($points) >= 4) {
                        $trend = self::analyzeTimeSeries($points, $c['effective_warn_dbm'], $c['crit_low_dbm']);
                        $rrdAnalyzedCount++;
                    }
                }
            }

            $signals = [];
            $riskScore = 0;

            // Signal A: Gradual deterioration
            if ($trend !== null && ! empty($trend['degrading'])) {
                $signals[] = 'gradual_degradation';
                $riskScore += 45;
                $degradingCount++;
            } elseif ($trend === null && $c['poll_delta_db'] !== null && $c['poll_delta_db'] <= -1.5) {
                $signals[] = 'sudden_power_drop';
                $riskScore += 30;
                $degradingCount++;
            }

            // Signal B: Approaching or below threshold
            if ($c['margin_to_crit_db'] !== null && $c['margin_to_crit_db'] <= 0.0) {
                $signals[] = 'below_critical_threshold';
                $riskScore += 50;
            } elseif ($c['margin_to_warn_db'] !== null && $c['margin_to_warn_db'] <= 0.0) {
                $signals[] = 'below_warning_threshold';
                $riskScore += 35;
            } elseif ($c['margin_to_warn_db'] !== null && $c['margin_to_warn_db'] <= 2.5) {
                $signals[] = 'low_optical_margin';
                $riskScore += 20;
            }

            if ($trend !== null && $trend['estimated_days_to_warn'] !== null && $trend['estimated_days_to_warn'] <= 30.0) {
                $signals[] = 'threshold_breach_forecast_30d';
                $riskScore += 25;
            }

            // Signal C: Intermittent optical fluctuations
            if ($trend !== null && ! empty($trend['fluctuating'])) {
                $signals[] = 'intermittent_fluctuation';
                $riskScore += 30;
                $fluctuatingCount++;
            } elseif ($trend === null && $c['poll_delta_db'] !== null && abs($c['poll_delta_db']) >= 2.0) {
                $signals[] = 'intermittent_fluctuation';
                $riskScore += 20;
                $fluctuatingCount++;
            }

            // Signal D: Temperature-related degradation
            $tempInfo = null;
            if ($c['temp'] !== null) {
                $tVal = round((float) $c['temp']['sensor_current'], 1);
                $tWarn = is_numeric($c['temp']['sensor_limit_warn']) ? (float) $c['temp']['sensor_limit_warn'] : null;
                $tempHot = ($tVal >= 55.0) || ($tWarn !== null && $tVal >= ($tWarn - 5.0));
                $tempInfo = [
                    'sensor_descr' => (string) ($c['temp']['sensor_descr'] ?? ''),
                    'temp_c' => $tVal,
                    'warn_c' => $tWarn,
                    'elevated' => $tempHot,
                ];
                if ($tempHot && ($signals !== [] || $tVal >= 65.0)) {
                    $signals[] = 'temperature_correlated_degradation';
                    $riskScore += 25;
                    $tempCorrelatedCount++;
                }
            }

            // Signal E: Increasing CRC / interface error deltas correlated with optical health
            $portInfo = null;
            if ($c['port'] !== null) {
                $inErrDelta = (int) ($c['port']['ifInErrors_delta'] ?? 0);
                $outErrDelta = (int) ($c['port']['ifOutErrors_delta'] ?? 0);
                $inDiscDelta = (int) ($c['port']['ifInDiscards_delta'] ?? 0);
                $portInfo = [
                    'port_id' => (int) $c['port']['port_id'],
                    'ifName' => (string) ($c['port']['ifName'] ?: $c['port']['ifDescr']),
                    'ifAlias' => (string) ($c['port']['ifAlias'] ?? ''),
                    'ifOperStatus' => (string) ($c['port']['ifOperStatus'] ?? ''),
                    'ifInErrors_delta' => $inErrDelta,
                    'ifOutErrors_delta' => $outErrDelta,
                    'ifInDiscards_delta' => $inDiscDelta,
                    'ifInErrors_total' => (int) ($c['port']['ifInErrors'] ?? 0),
                ];
                if (($inErrDelta > 0 || $outErrDelta > 0) && ($signals !== [] || ($c['margin_to_warn_db'] !== null && $c['margin_to_warn_db'] <= 4.0) || $c['current_dbm'] <= -12.0)) {
                    $signals[] = 'crc_errors_correlated';
                    $riskScore += 35;
                    $crcCorrelatedCount++;
                }
            }

            if ($signals === []) {
                continue;
            }

            $severity = $riskScore >= 65 ? 'critical' : ($riskScore >= 35 ? 'warning' : 'watch');
            $suspects[] = [
                'severity' => $severity,
                'risk_score' => $riskScore,
                'device_id' => (int) $dev->device_id,
                'hostname' => (string) $dev->hostname,
                'sensor_id' => (int) $s->sensor_id,
                'sensor_descr' => (string) ($s->sensor_descr ?? ''),
                'role' => $c['role'],
                'current_dbm' => $c['current_dbm'],
                'prev_dbm' => $c['prev_dbm'],
                'warn_low_dbm' => $c['warn_low_dbm'],
                'crit_low_dbm' => $c['crit_low_dbm'],
                'margin_to_warn_db' => $c['margin_to_warn_db'],
                'signals' => $signals,
                'trend_'.$days.'d' => $trend,
                'temperature' => $tempInfo,
                'port' => $portInfo,
            ];
        }

        usort($suspects, static fn (array $a, array $b): int => $b['risk_score'] <=> $a['risk_score']);

        // 5. Cross-link comparison: compare both sides of fiber links via LLDP/CDP `links`
        $asymmetricLinks = [];
        if (Schema::hasTable('links') && $sensorsByPortId !== []) {
            $linkRows = DB::table('links')
                ->select(['local_device_id', 'local_port_id', 'remote_device_id', 'remote_port_id'])
                ->whereIn('local_device_id', $devIds)
                ->where('remote_device_id', '>', 0)
                ->where('remote_port_id', '>', 0)
                ->limit(1000)
                ->get();

            $seenPairs = [];
            foreach ($linkRows as $lnk) {
                $lp = (int) $lnk->local_port_id;
                $rp = (int) $lnk->remote_port_id;
                $pairKey = min($lp, $rp).'-'.max($lp, $rp);
                if (isset($seenPairs[$pairKey])) {
                    continue;
                }
                $seenPairs[$pairKey] = true;

                if (! isset($sensorsByPortId[$lp]) || ! isset($sensorsByPortId[$rp])) {
                    continue;
                }

                $localS = $sensorsByPortId[$lp];
                $remoteS = $sensorsByPortId[$rp];
                $cmp = self::compareLinkSides(
                    $localS['tx'] ?? null,
                    $localS['rx'] ?? null,
                    $remoteS['tx'] ?? null,
                    $remoteS['rx'] ?? null
                );

                if (! empty($cmp['flagged'])) {
                    $lDev = $devices->get((int) $lnk->local_device_id);
                    $rDev = $devices->get((int) $lnk->remote_device_id);
                    $lPort = $portById[$lp] ?? null;
                    $rPort = $portById[$rp] ?? null;

                    $asymmetricLinks[] = array_merge([
                        'local_device_id' => (int) $lnk->local_device_id,
                        'local_hostname' => $lDev !== null ? (string) $lDev->hostname : 'device#'.(int) $lnk->local_device_id,
                        'local_port' => $lPort !== null ? (string) ($lPort['ifName'] ?: $lPort['ifDescr']) : 'port#'.$lp,
                        'remote_device_id' => (int) $lnk->remote_device_id,
                        'remote_hostname' => $rDev !== null ? (string) $rDev->hostname : 'device#'.(int) $lnk->remote_device_id,
                        'remote_port' => $rPort !== null ? (string) ($rPort['ifName'] ?: $rPort['ifDescr']) : 'port#'.$rp,
                    ], $cmp);
                }
            }

            usort($asymmetricLinks, static fn (array $a, array $b): int => ($b['asymmetry_db'] ?? 0) <=> ($a['asymmetry_db'] ?? 0));
        }

        return [
            'source' => 'native_db',
            'lookback_days' => $days,
            'rrd_trend_enabled' => $rrdAvailable,
            'rrd_sensors_analyzed' => $rrdAnalyzedCount,
            'devices_scanned' => count($devIds),
            'optical_sensors_scanned' => $dbmRows->count(),
            'summary' => [
                'total_suspect_transceivers' => count($suspects),
                'gradually_degrading' => $degradingCount,
                'intermittent_fluctuations' => $fluctuatingCount,
                'asymmetric_fiber_links' => count($asymmetricLinks),
                'temperature_correlated' => $tempCorrelatedCount,
                'crc_error_correlated' => $crcCorrelatedCount,
            ],
            'suspect_transceivers' => array_slice($suspects, 0, $limit),
            'asymmetric_links' => array_slice($asymmetricLinks, 0, 15),
        ];
    }

    private static function classifyOpticalRole(string $descr): string
    {
        $d = strtolower($descr);
        if (preg_match('/\b(rx|receive|received|input|in\s*power)\b/', $d) === 1) {
            return 'rx';
        }
        if (preg_match('/\b(tx|transmit|transmitted|output|out\s*power|bias)\b/', $d) === 1) {
            return 'tx';
        }

        return 'unknown';
    }

    /**
     * @param array<int, array<string, mixed>> $ports
     * @return array<string, mixed>|null
     */
    private static function matchSensorToPort(string $sensorDescr, array $ports): ?array
    {
        $d = strtolower($sensorDescr);
        $best = null;
        $bestLen = 0;

        foreach ($ports as $p) {
            foreach ([(string) ($p['ifName'] ?? ''), (string) ($p['ifDescr'] ?? '')] as $candidate) {
                $cand = strtolower(trim($candidate));
                if (strlen($cand) < 2) {
                    continue;
                }
                if (str_contains($d, $cand) && strlen($cand) > $bestLen) {
                    $best = $p;
                    $bestLen = strlen($cand);
                }
            }
        }

        return $best;
    }

    /**
     * @param array<int, array<string, mixed>> $temps
     * @return array<string, mixed>|null
     */
    private static function matchSensorToTemp(string $dbmDescr, mixed $entIndex, array $temps): ?array
    {
        if ($entIndex !== null && (string) $entIndex !== '' && (string) $entIndex !== '0') {
            foreach ($temps as $t) {
                if ((string) ($t['entPhysicalIndex'] ?? '') === (string) $entIndex) {
                    return $t;
                }
            }
        }

        // Match by shared port token (e.g. "1/1/24", "Te1/0/1", "Gi0/1", "sfp-sfpplus1")
        if (preg_match('/([a-z0-9_-]*\d+\/\d+(?:\/\d+)?|sfp[a-z0-9_-]*|qsfp[a-z0-9_-]*|eth\d+)/i', $dbmDescr, $m) === 1) {
            $tok = strtolower($m[1]);
            foreach ($temps as $t) {
                if (str_contains(strtolower((string) ($t['sensor_descr'] ?? '')), $tok)) {
                    return $t;
                }
            }
        }

        return null;
    }

    private static function resolveRrdDir(): ?string
    {
        try {
            if (class_exists(LibrenmsConfig::class)) {
                $dir = (string) LibrenmsConfig::get('rrd_dir', '');
                if ($dir !== '' && is_dir($dir)) {
                    return rtrim($dir, '/');
                }
            }
        } catch (Throwable) {
            // Fall through to default path check
        }

        return is_dir('/opt/librenms/rrd') ? '/opt/librenms/rrd' : null;
    }

    private static function rrdtoolAvailable(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $proc = @proc_open(['rrdtool', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            return $cached = false;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return $cached = ($code === 0);
    }

    private static function findSensorRrdFile(string $rrdDir, string $hostname, string $class, string $type, string $index): ?string
    {
        $safeHost = preg_replace('/[^a-zA-Z0-9._-]/', '', $hostname) ?: '';
        if ($safeHost === '' || str_contains($safeHost, '..')) {
            return null;
        }
        $hostDir = $rrdDir.'/'.$safeHost;
        if (! is_dir($hostDir)) {
            return null;
        }

        $safeClass = preg_replace('/[^a-zA-Z0-9_-]/', '', $class) ?: 'dbm';
        $safeType = preg_replace('/[^a-zA-Z0-9._-]/', '-', $type) ?: '';
        $safeIdx = preg_replace('/[^a-zA-Z0-9._-]/', '-', $index) ?: '';

        $candidates = [
            "{$hostDir}/sensor-{$safeClass}-{$safeType}-{$safeIdx}.rrd",
            "{$hostDir}/sensor-{$safeClass}-{$type}-{$index}.rrd",
        ];
        foreach ($candidates as $path) {
            if (! str_contains($path, '..') && is_file($path) && is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Reads historical RRD samples via safe array-form proc_open (no shell interpolation).
     *
     * @return array<int, array{ts: int, value: float}>
     */
    private static function fetchRrdSeries(string $rrdFile, int $days): array
    {
        $cmd = ['rrdtool', 'fetch', $rrdFile, 'AVERAGE', '-s', '-'.$days.'d', '-e', 'now'];
        $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            return [];
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $out = '';
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $chunk = fread($pipes[1], 16384);
            if ($chunk !== false && $chunk !== '') {
                $out .= $chunk;
                if (strlen($out) > 256000) {
                    break;
                }
            }
            $status = proc_get_status($proc);
            if (! $status['running']) {
                $rest = stream_get_contents($pipes[1]);
                if (is_string($rest)) {
                    $out .= $rest;
                }
                break;
            }
            usleep(10000);
        }

        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_get_status($proc);
        if ($status['running']) {
            proc_terminate($proc);
        }
        proc_close($proc);

        $points = [];
        foreach (explode("\n", $out) as $line) {
            if (preg_match('/^\s*(\d+):\s+([+-]?\d+(?:\.\d+)?(?:e[+-]?\d+)?)\s*$/i', $line, $m) === 1) {
                $val = (float) $m[2];
                if (is_finite($val) && $val > -40.0 && $val <= 20.0) {
                    $points[] = ['ts' => (int) $m[1], 'value' => $val];
                }
            }
        }

        // Downsample to at most 180 evenly spaced points for fast regression
        $count = count($points);
        if ($count > 180) {
            $step = (int) ceil($count / 180);
            $sampled = [];
            for ($i = 0; $i < $count; $i += $step) {
                $sampled[] = $points[$i];
            }
            if ($sampled[count($sampled) - 1]['ts'] !== $points[$count - 1]['ts']) {
                $sampled[] = $points[$count - 1];
            }

            return $sampled;
        }

        return $points;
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
