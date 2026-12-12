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
}
