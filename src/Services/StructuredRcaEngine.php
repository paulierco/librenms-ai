<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Structured Root Cause Investigation Engine (v2.27.0 — Section 6.2 #5).
 *
 * Operates important incident investigations through an explicit, bounded state machine:
 *   1. Incoming incident -> Identify scope & affected assets
 *   2. Collect operational evidence (bounded by max_iterations, max_tool_calls, max_duration_seconds)
 *   3. Generate candidate hypotheses
 *   4. Test supporting evidence
 *   5. Check contradictory evidence
 *   6. Evidence sufficient?
 *        - No (and budget remains) -> Identify missing information -> loop to Collect operational evidence
 *        - Yes (or budget exhausted) -> Rank likely causes -> Produce 7-section investigation report
 */
final class StructuredRcaEngine
{
    public const DEFAULT_MAX_ITERATIONS = 3;
    public const DEFAULT_MAX_TOOL_CALLS = 12;
    public const DEFAULT_MAX_DURATION_SECONDS = 45;

    /**
     * Runs a bounded, deterministic structured root-cause investigation.
     *
     * @param array<string, mixed> $incident Keys: title, description, affected_assets (array), initial_evidence (array)
     * @param callable(int, array<int, string>, array<string, mixed>): array{evidence: array<int, array<string, mixed>>, tool_calls_used: int, tool_duration_ms?: int} $evidenceCollector
     *   Receives ($iteration, $missingInfoList, $currentState) and returns newly collected evidence items + tool call count.
     * @param callable(array<int, array<string, mixed>>, array<string, mixed>): array<int, array{
     *   cause: string,
     *   supporting: array<int, string>,
     *   contradictory: array<int, string>,
     *   missing: array<int, string>,
     *   recommended_steps?: array<int, string>
     * }> $hypothesisEvaluator
     * @param array{max_iterations?: int, max_tool_calls?: int, max_duration_seconds?: int, min_confidence_score?: float} $bounds
     * @return array<string, mixed>
     */
    public static function investigate(
        array $incident,
        callable $evidenceCollector,
        callable $hypothesisEvaluator,
        array $bounds = []
    ): array {
        $t0 = microtime(true);
        $maxIterations = max(1, min(6, (int) ($bounds['max_iterations'] ?? self::DEFAULT_MAX_ITERATIONS)));
        $maxToolCalls = max(1, min(40, (int) ($bounds['max_tool_calls'] ?? self::DEFAULT_MAX_TOOL_CALLS)));
        $maxDurationSec = max(5, min(180, (int) ($bounds['max_duration_seconds'] ?? self::DEFAULT_MAX_DURATION_SECONDS)));
        $minConfidenceScore = max(0.3, min(0.95, (float) ($bounds['min_confidence_score'] ?? 0.65)));

        // Phase 1: Identify scope and affected assets
        $affectedAssets = array_values(array_unique(array_filter(array_map('strval', (array) ($incident['affected_assets'] ?? [])))));
        $evidence = is_array($incident['initial_evidence'] ?? null) ? array_values($incident['initial_evidence']) : [];
        $trace = [
            ['phase' => 'identify_scope', 'affected_assets_count' => count($affectedAssets)],
        ];

        $iteration = 0;
        $toolCallsUsed = 0;
        $toolDurationMs = 0;
        $missingInfo = [];
        $rankedHypotheses = [];
        $budgetExhaustedReason = null;

        while ($iteration < $maxIterations) {
            $iteration++;
            $elapsedSec = microtime(true) - $t0;
            if ($elapsedSec >= $maxDurationSec) {
                $budgetExhaustedReason = "Investigation wall-clock limit ({$maxDurationSec}s) reached.";
                break;
            }
            if ($toolCallsUsed >= $maxToolCalls) {
                $budgetExhaustedReason = "Maximum tool-call budget ({$maxToolCalls}) reached.";
                break;
            }

            // Phase 2: Collect operational evidence
            $collected = $evidenceCollector($iteration, $missingInfo, [
                'affected_assets' => $affectedAssets,
                'evidence_count' => count($evidence),
                'remaining_tool_calls' => max(0, $maxToolCalls - $toolCallsUsed),
            ]);
            $newItems = is_array($collected['evidence'] ?? null) ? $collected['evidence'] : [];
            $callsDelta = max(0, (int) ($collected['tool_calls_used'] ?? 0));
            $toolCallsUsed += $callsDelta;
            $toolDurationMs += max(0, (int) ($collected['tool_duration_ms'] ?? 0));
            foreach ($newItems as $item) {
                $evidence[] = $item;
            }
            $trace[] = [
                'phase' => 'collect_evidence',
                'iteration' => $iteration,
                'new_evidence_items' => count($newItems),
                'tool_calls_used' => $callsDelta,
            ];

            // Phases 3–5: Generate hypotheses, test supporting evidence & check contradictory evidence
            $rawHypotheses = $hypothesisEvaluator($evidence, [
                'incident' => $incident,
                'affected_assets' => $affectedAssets,
                'iteration' => $iteration,
            ]);
            $rankedHypotheses = self::rankHypotheses($rawHypotheses);
            $trace[] = [
                'phase' => 'evaluate_hypotheses',
                'iteration' => $iteration,
                'hypothesis_count' => count($rankedHypotheses),
                'top_score' => $rankedHypotheses[0]['score'] ?? 0.0,
            ];

            // Phase 6: Check evidence sufficiency
            $top = $rankedHypotheses[0] ?? null;
            $topScore = $top !== null ? (float) $top['score'] : 0.0;
            $missingInfo = $top !== null ? (array) ($top['missing'] ?? []) : ['Additional operational telemetry'];
            $sufficient = $top !== null
                && $topScore >= $minConfidenceScore
                && count((array) ($top['supporting'] ?? [])) >= 2
                && count((array) ($top['contradictory'] ?? [])) === 0;

            $trace[] = [
                'phase' => 'check_sufficiency',
                'iteration' => $iteration,
                'sufficient' => $sufficient,
                'missing_count' => count($missingInfo),
            ];

            if ($sufficient) {
                break;
            }

            if ($iteration < $maxIterations && $missingInfo !== [] && $toolCallsUsed < $maxToolCalls && (microtime(true) - $t0) < $maxDurationSec) {
                $trace[] = [
                    'phase' => 'identify_missing_information',
                    'iteration' => $iteration,
                    'missing' => $missingInfo,
                ];
            } else {
                if ($iteration >= $maxIterations) {
                    $budgetExhaustedReason = "Maximum investigation iterations ({$maxIterations}) reached.";
                }
                break;
            }
        }

        // Phase 7: Produce final 7-section investigation report
        $top = $rankedHypotheses[0] ?? null;
        $alternatives = array_slice($rankedHypotheses, 1, 3);
        $topConfidence = $top !== null ? (string) $top['confidence'] : EvidenceFormatter::CONFIDENCE_INCONCLUSIVE;

        $remainingUncertainty = [];
        if ($top !== null && ! empty($top['missing'])) {
            foreach ((array) $top['missing'] as $m) {
                $remainingUncertainty[] = (string) $m;
            }
        }
        if ($top !== null && ! empty($top['contradictory'])) {
            $remainingUncertainty[] = 'Contradictory evidence remains unresolved and lowers certainty.';
        }
        if ($budgetExhaustedReason !== null) {
            $remainingUncertainty[] = $budgetExhaustedReason;
        }
        if ($top === null) {
            $remainingUncertainty[] = 'No supported root-cause hypothesis could be established from collected evidence.';
        }

        $report = [
            'most_likely_cause' => $top !== null ? (string) $top['cause'] : 'Inconclusive — insufficient evidence',
            'confidence' => $topConfidence,
            'alternative_explanations' => array_map(
                static fn (array $h): array => ['cause' => $h['cause'], 'confidence' => $h['confidence'], 'score' => $h['score']],
                $alternatives
            ),
            'supporting_evidence' => $top !== null ? array_values((array) $top['supporting']) : [],
            'contradictory_evidence' => $top !== null ? array_values((array) $top['contradictory']) : [],
            'affected_infrastructure' => $affectedAssets,
            'recommended_next_steps' => $top !== null && ! empty($top['recommended_steps'])
                ? array_values((array) $top['recommended_steps'])
                : ['Collect missing telemetry before making configuration or hardware changes.'],
            'remaining_uncertainty' => array_values(array_unique($remainingUncertainty)),
        ];

        $totalMs = (int) round((microtime(true) - $t0) * 1000);
        $trace[] = ['phase' => 'produce_investigation_report', 'confidence' => $topConfidence];

        return [
            'report' => $report,
            'markdown' => self::renderReportMarkdown($report),
            'bounds' => [
                'max_iterations' => $maxIterations,
                'max_tool_calls' => $maxToolCalls,
                'max_duration_seconds' => $maxDurationSec,
                'iterations_used' => $iteration,
                'tool_calls_used' => $toolCallsUsed,
                'tool_duration_ms' => $toolDurationMs,
                'total_duration_ms' => $totalMs,
                'budget_exhausted_reason' => $budgetExhaustedReason,
            ],
            'trace' => $trace,
        ];
    }

    /**
     * Deterministically ranks candidate hypotheses by supporting vs contradictory vs missing evidence.
     *
     * @param array<int, array<string, mixed>> $hypotheses
     * @return array<int, array<string, mixed>>
     */
    public static function rankHypotheses(array $hypotheses): array
    {
        $ranked = [];
        foreach ($hypotheses as $h) {
            $sup = array_values(array_filter(array_map('strval', (array) ($h['supporting'] ?? []))));
            $con = array_values(array_filter(array_map('strval', (array) ($h['contradictory'] ?? []))));
            $mis = array_values(array_filter(array_map('strval', (array) ($h['missing'] ?? []))));

            $supCount = count($sup);
            $conCount = count($con);
            $misCount = count($mis);

            if ($supCount === 0) {
                $score = 0.0;
            } else {
                $raw = ($supCount * 0.35) - ($conCount * 0.35) - ($misCount * 0.10);
                $score = max(0.0, min(1.0, round($raw, 2)));
            }

            $confidence = match (true) {
                $supCount === 0 || $score < 0.25 => EvidenceFormatter::CONFIDENCE_INCONCLUSIVE,
                $score >= 0.70 && $conCount === 0 => EvidenceFormatter::CONFIDENCE_HIGH,
                $score >= 0.45 => EvidenceFormatter::CONFIDENCE_MEDIUM,
                default => EvidenceFormatter::CONFIDENCE_LOW,
            };

            $ranked[] = [
                'cause' => trim((string) ($h['cause'] ?? 'Unknown cause')),
                'score' => $score,
                'confidence' => $confidence,
                'supporting' => $sup,
                'contradictory' => $con,
                'missing' => $mis,
                'recommended_steps' => array_values(array_filter(array_map('strval', (array) ($h['recommended_steps'] ?? [])))),
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return $ranked;
    }

    /**
     * Renders the 7-section structured investigation report as clean Markdown.
     *
     * @param array<string, mixed> $report
     */
    public static function renderReportMarkdown(array $report): string
    {
        $lines = [
            '### Structured Root Cause Investigation Report',
            '',
            '- **Most likely cause:** '.(string) ($report['most_likely_cause'] ?? 'Inconclusive').' (Confidence: **'.(string) ($report['confidence'] ?? 'Inconclusive').'**)',
        ];

        $alts = (array) ($report['alternative_explanations'] ?? []);
        $lines[] = '- **Alternative explanations:** '.($alts !== []
            ? implode('; ', array_map(static fn (array $a): string => $a['cause'].' ('.$a['confidence'].')', $alts))
            : 'None identified');

        $lines[] = '- **Supporting evidence:** '.(! empty($report['supporting_evidence']) ? implode('; ', (array) $report['supporting_evidence']) : 'None');
        $lines[] = '- **Contradictory evidence:** '.(! empty($report['contradictory_evidence']) ? implode('; ', (array) $report['contradictory_evidence']) : 'None observed');
        $lines[] = '- **Affected infrastructure:** '.(! empty($report['affected_infrastructure']) ? implode(', ', (array) $report['affected_infrastructure']) : 'Unspecified');
        $lines[] = '- **Recommended next steps:** '.(! empty($report['recommended_next_steps']) ? implode('; ', (array) $report['recommended_next_steps']) : 'None');
        $lines[] = '- **Remaining uncertainty:** '.(! empty($report['remaining_uncertainty']) ? implode('; ', (array) $report['remaining_uncertainty']) : 'None');

        return implode("\n", $lines);
    }

    /**
     * #9: Deterministic Cross-Source Contradiction Detector.
     * Identifies conflicting evidence across LibreNMS, WebSSH/live CLI, LLDP, Graylog,
     * and polling freshness so the AI investigates monitoring freshness BEFORE diagnosing
     * a physical failure.
     *
     * @param array{
     *   librenms_oper_status?: string,
     *   live_ssh_oper_status?: string,
     *   lldp_neighbor_visible?: bool,
     *   polling_age_minutes?: int|float,
     *   graylog_link_down_events?: int,
     *   snmp_reachable?: bool,
     *   icmp_reachable?: bool,
     *   port_errors_delta?: int,
     *   optical_rx_dbm?: float
     * } $signals
     * @return array{
     *   has_contradictions: bool,
     *   investigate_monitoring_freshness_first: bool,
     *   contradictions: array<int, array{code: string, severity: string, detail: string, recommended_check: string}>
     * }
     */
    public static function detectContradictions(array $signals): array
    {
        $contradictions = [];
        $checkFreshnessFirst = false;

        $lnmsOper = strtolower(trim((string) ($signals['librenms_oper_status'] ?? '')));
        $sshOper = strtolower(trim((string) ($signals['live_ssh_oper_status'] ?? '')));
        $lldpVisible = ! empty($signals['lldp_neighbor_visible']);
        $pollAgeMin = isset($signals['polling_age_minutes']) && is_numeric($signals['polling_age_minutes'])
            ? (float) $signals['polling_age_minutes'] : null;
        $graylogDown = isset($signals['graylog_link_down_events']) ? (int) $signals['graylog_link_down_events'] : null;

        if ($lnmsOper === 'down' && $sshOper === 'up') {
            $checkFreshnessFirst = true;
            $contradictions[] = [
                'code' => 'librenms_vs_live_ssh_conflict',
                'severity' => 'critical',
                'detail' => 'LibreNMS reports interface DOWN, but live WebSSH/CLI diagnostic output shows interface UP.',
                'recommended_check' => 'Verify LibreNMS polling freshness and SNMP reachability before diagnosing a physical failure.',
            ];
        }

        if ($lnmsOper === 'down' && $lldpVisible) {
            $checkFreshnessFirst = true;
            $contradictions[] = [
                'code' => 'down_port_with_visible_lldp',
                'severity' => 'warning',
                'detail' => 'LibreNMS reports interface DOWN, yet LLDP neighbor remains visible.',
                'recommended_check' => 'Check LLDP neighbor hold-timer vs LibreNMS poller lag.',
            ];
        }

        if ($lnmsOper === 'down' && $pollAgeMin !== null && $pollAgeMin > 15.0) {
            $checkFreshnessFirst = true;
            $contradictions[] = [
                'code' => 'stale_polling_on_reported_down',
                'severity' => 'critical',
                'detail' => sprintf('Interface reported DOWN, but polling data is %.0f minutes old (>15m freshness threshold).', $pollAgeMin),
                'recommended_check' => 'Investigate poller health and force/verify fresh SNMP poll before physical dispatch.',
            ];
        }

        if ($lnmsOper === 'down' && $graylogDown === 0 && ($sshOper === 'up' || $lldpVisible || ($pollAgeMin !== null && $pollAgeMin > 15.0))) {
            $contradictions[] = [
                'code' => 'missing_graylog_link_down_event',
                'severity' => 'warning',
                'detail' => 'Graylog contains 0 corresponding link-down syslog events for the reported interface down state.',
                'recommended_check' => 'Confirm whether syslog forwarding is active and whether the link actually flapped.',
            ];
        }

        if (array_key_exists('snmp_reachable', $signals) && array_key_exists('icmp_reachable', $signals) && ! $signals['snmp_reachable'] && $signals['icmp_reachable']) {
            $checkFreshnessFirst = true;
            $contradictions[] = [
                'code' => 'snmp_down_icmp_up',
                'severity' => 'warning',
                'detail' => 'SNMP polling failed while ICMP ping succeeds — indicates monitoring/SNMP/ACL issue rather than device outage.',
                'recommended_check' => 'Check SNMP credentials, SNMPv3 auth, management ACLs, and poller reachability.',
            ];
        }

        if (isset($signals['port_errors_delta'], $signals['optical_rx_dbm']) && (int) $signals['port_errors_delta'] === 0 && (float) $signals['optical_rx_dbm'] <= -18.0) {
            $contradictions[] = [
                'code' => 'zero_errors_with_critical_optics',
                'severity' => 'warning',
                'detail' => sprintf('Port shows 0 error deltas despite critically low optical RX power (%.1f dBm).', (float) $signals['optical_rx_dbm']),
                'recommended_check' => 'Verify transceiver DDM calibration and check if port traffic is currently idle.',
            ];
        }

        return [
            'has_contradictions' => $contradictions !== [],
            'investigate_monitoring_freshness_first' => $checkFreshnessFirst,
            'contradictions' => $contradictions,
        ];
    }

    /**
     * Compares two investigations of the same incident (e.g. before vs after remediation).
     * Automatically highlights disappeared symptoms, remaining symptoms, new regressions,
     * and changed evidence metrics.
     *
     * @param array{label?: string, symptoms?: array<int, string>, evidence?: array<string, scalar>, confidence?: string} $before
     * @param array{label?: string, symptoms?: array<int, string>, evidence?: array<string, scalar>, confidence?: string} $after
     * @return array{
     *   before_label: string,
     *   after_label: string,
     *   remediation_verdict: string,
     *   disappeared_symptoms: array<int, string>,
     *   remaining_symptoms: array<int, string>,
     *   new_symptoms: array<int, string>,
     *   changed_evidence: array<int, array{metric: string, before: mixed, after: mixed, change: string}>,
     *   confidence_shift: string,
     *   markdown: string
     * }
     */
    public static function compareInvestigations(array $before, array $after): array
    {
        $beforeLabel = (string) ($before['label'] ?? 'Before remediation');
        $afterLabel = (string) ($after['label'] ?? 'After remediation');

        $normSym = static function (array $list): array {
            $map = [];
            foreach ($list as $s) {
                $clean = trim((string) $s);
                if ($clean !== '') {
                    $map[strtolower($clean)] = $clean;
                }
            }

            return $map;
        };

        $bSym = $normSym((array) ($before['symptoms'] ?? []));
        $aSym = $normSym((array) ($after['symptoms'] ?? []));

        $disappeared = [];
        $remaining = [];
        $newSymptoms = [];

        foreach ($bSym as $k => $v) {
            if (! isset($aSym[$k])) {
                $disappeared[] = $v;
            } else {
                $remaining[] = $v;
            }
        }
        foreach ($aSym as $k => $v) {
            if (! isset($bSym[$k])) {
                $newSymptoms[] = $v;
            }
        }

        $bEv = is_array($before['evidence'] ?? null) ? $before['evidence'] : [];
        $aEv = is_array($after['evidence'] ?? null) ? $after['evidence'] : [];
        $allKeys = array_values(array_unique(array_merge(array_keys($bEv), array_keys($aEv))));
        $changedEvidence = [];

        foreach ($allKeys as $k) {
            $bv = $bEv[$k] ?? null;
            $av = $aEv[$k] ?? null;
            if ($bv === $av) {
                continue;
            }
            $change = 'changed';
            if (is_numeric($bv) && is_numeric($av)) {
                $delta = (float) $av - (float) $bv;
                $change = sprintf('%+.2f', $delta);
            } elseif ($bv === null) {
                $change = 'added';
            } elseif ($av === null) {
                $change = 'removed';
            }
            $changedEvidence[] = [
                'metric' => (string) $k,
                'before' => $bv,
                'after' => $av,
                'change' => $change,
            ];
        }

        $verdict = 'unchanged';
        if ($newSymptoms !== []) {
            $verdict = 'regressed';
        } elseif ($remaining === [] && $disappeared !== []) {
            $verdict = 'resolved';
        } elseif ($disappeared !== [] && $remaining !== []) {
            $verdict = 'partially_improved';
        }

        $confShift = (string) ($before['confidence'] ?? 'Unknown').' -> '.(string) ($after['confidence'] ?? 'Unknown');

        $mdLines = [
            "### Investigation Comparison ({$beforeLabel} vs {$afterLabel})",
            '- **Verdict:** **'.strtoupper($verdict).'** (Confidence: '.$confShift.')',
            '- **Disappeared symptoms:** '.($disappeared !== [] ? implode('; ', $disappeared) : 'None'),
            '- **Remaining symptoms:** '.($remaining !== [] ? implode('; ', $remaining) : 'None'),
            '- **New symptoms / regressions:** '.($newSymptoms !== [] ? implode('; ', $newSymptoms) : 'None'),
            '- **Changed evidence:** '.($changedEvidence !== []
                ? implode('; ', array_map(static fn (array $e): string => "{$e['metric']}: ".json_encode($e['before']).' -> '.json_encode($e['after'])." ({$e['change']})", $changedEvidence))
                : 'No evidence changes'),
        ];

        return [
            'before_label' => $beforeLabel,
            'after_label' => $afterLabel,
            'remediation_verdict' => $verdict,
            'disappeared_symptoms' => $disappeared,
            'remaining_symptoms' => $remaining,
            'new_symptoms' => $newSymptoms,
            'changed_evidence' => $changedEvidence,
            'confidence_shift' => $confShift,
            'markdown' => implode("\n", $mdLines),
        ];
    }
}
