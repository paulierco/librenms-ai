<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

/**
 * Incident Replay & AI Model Evaluation Framework (v2.24.0 — Section 6.7).
 *
 * Captures real resolved production incidents (question, evidence snapshot, tools executed,
 * AI diagnosis, engineer-confirmed root cause, actual resolution, false assumptions, token usage,
 * investigation duration, and engineering time saved) so the team can:
 *   1. Replay real incidents across different local LLMs (e.g. DeepSeek, Qwen, GLM, smaller models).
 *   2. Compare root-cause accuracy, latency, tool calls, and regression deltas whenever prompts or tools change.
 *   3. Measure actual engineering hours saved across the NOC team.
 */
final class IncidentReplayService
{
    private readonly string $filePath;

    public function __construct(?string $baseDir = null)
    {
        if ($baseDir !== null && $baseDir !== '') {
            $dir = rtrim($baseDir, '/');
        } elseif (function_exists('storage_path')) {
            $dir = storage_path('app/librenms-ai/replay_dataset');
        } else {
            $dir = rtrim(sys_get_temp_dir(), '/').'/librenms-ai-replay';
        }
        if (! is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        $this->filePath = $dir.'/resolved_incidents.json';
    }

    /**
     * Records a resolved incident into the replay evaluation dataset.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function recordResolvedIncident(array $record): array
    {
        $items = $this->loadAll();
        $id = 'RPL-'.str_pad((string) (count($items) + 1), 4, '0', STR_PAD_LEFT);

        $entry = [
            'replay_id' => $id,
            'recorded_at' => gmdate('c'),
            'original_question' => trim((string) ($record['original_question'] ?? '')),
            'evidence_snapshot' => (string) ($record['evidence_snapshot'] ?? ''),
            'tools_executed' => array_values(array_map('strval', (array) ($record['tools_executed'] ?? []))),
            'ai_diagnosis' => trim((string) ($record['ai_diagnosis'] ?? '')),
            'confirmed_root_cause' => trim((string) ($record['confirmed_root_cause'] ?? '')),
            'actual_resolution' => trim((string) ($record['actual_resolution'] ?? '')),
            'false_assumptions' => array_values(array_map('strval', (array) ($record['false_assumptions'] ?? []))),
            'expected_keywords' => array_values(array_map('strval', (array) ($record['expected_keywords'] ?? []))),
            'model' => trim((string) ($record['model'] ?? 'unknown')),
            'hardware' => trim((string) ($record['hardware'] ?? '')),
            'firmware' => trim((string) ($record['firmware'] ?? '')),
            'site' => trim((string) ($record['site'] ?? '')),
            'category' => trim((string) ($record['category'] ?? '')),
            'token_usage' => (int) ($record['token_usage'] ?? 0),
            'duration_ms' => (int) ($record['duration_ms'] ?? 0),
            'estimated_minutes_saved' => max(0.0, (float) ($record['estimated_minutes_saved'] ?? 0.0)),
        ];

        $items[] = $entry;
        $this->saveAll($items);

        return $entry;
    }

    /** @return array<int, array<string, mixed>> */
    public function loadAll(): array
    {
        if (! is_file($this->filePath)) {
            return [];
        }
        $raw = @file_get_contents($this->filePath);
        if (! is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * Evaluates replay runs across multiple LLM models against the recorded ground-truth dataset.
     *
     * @param array<int, array<string, mixed>> $dataset
     * @param array<string, array<int, array{replay_id: string, diagnosis: string, duration_ms: int, tool_calls: int, tokens?: int}>> $modelRuns
     * @return array<int, array{model: string, cases: int, root_cause_accuracy_pct: float, avg_time_s: float, avg_tool_calls: float, avg_tokens: int}>
     */
    public static function evaluateModels(array $dataset, array $modelRuns): array
    {
        $byId = [];
        foreach ($dataset as $case) {
            if (! empty($case['replay_id'])) {
                $byId[(string) $case['replay_id']] = $case;
            }
        }

        $leaderboard = [];
        foreach ($modelRuns as $model => $runs) {
            $evaluated = 0;
            $correct = 0;
            $sumMs = 0;
            $sumTools = 0;
            $sumTokens = 0;

            foreach ($runs as $run) {
                $cid = (string) ($run['replay_id'] ?? '');
                if (! isset($byId[$cid])) {
                    continue;
                }
                $evaluated++;
                $sumMs += (int) ($run['duration_ms'] ?? 0);
                $sumTools += (int) ($run['tool_calls'] ?? 0);
                $sumTokens += (int) ($run['tokens'] ?? 0);

                $gt = $byId[$cid];
                $diagLower = strtolower((string) ($run['diagnosis'] ?? ''));
                $keywords = (array) ($gt['expected_keywords'] ?? []);
                if ($keywords === [] && ! empty($gt['confirmed_root_cause'])) {
                    $keywords = array_values(array_filter(
                        preg_split('/[^a-z0-9]+/i', strtolower((string) $gt['confirmed_root_cause'])) ?: [],
                        static fn (string $w): bool => strlen($w) >= 4
                    ));
                    $keywords = array_slice($keywords, 0, 4);
                }

                $hits = 0;
                foreach ($keywords as $kw) {
                    if ($kw !== '' && str_contains($diagLower, strtolower((string) $kw))) {
                        $hits++;
                    }
                }
                $ratio = count($keywords) > 0 ? ($hits / count($keywords)) : 0.0;
                if ($ratio >= 0.5) {
                    $correct++;
                }
            }

            $leaderboard[] = [
                'model' => $model,
                'cases' => $evaluated,
                'root_cause_accuracy_pct' => $evaluated > 0 ? round(($correct / $evaluated) * 100.0, 1) : 0.0,
                'avg_time_s' => $evaluated > 0 ? round(($sumMs / $evaluated) / 1000.0, 1) : 0.0,
                'avg_tool_calls' => $evaluated > 0 ? round($sumTools / $evaluated, 1) : 0.0,
                'avg_tokens' => $evaluated > 0 ? (int) round($sumTokens / $evaluated) : 0,
            ];
        }

        usort($leaderboard, static fn (array $a, array $b): int => $b['root_cause_accuracy_pct'] <=> $a['root_cause_accuracy_pct']);

        return $leaderboard;
    }

    /**
     * Records whether an engineer accepted, corrected, or rejected the AI's conclusion (Section 7.7 #3).
     *
     * @return array<string, mixed>|null
     */
    public function recordEngineerReview(string $replayId, string $verdict, string $correctionNote = '', string $reviewer = ''): ?array
    {
        $v = strtolower(trim($verdict));
        if (! in_array($v, ['accepted', 'corrected', 'rejected'], true)) {
            return null;
        }

        $items = $this->loadAll();
        $updated = null;
        foreach ($items as $idx => $it) {
            if (strtoupper((string) ($it['replay_id'] ?? '')) === strtoupper(trim($replayId))) {
                $it['engineer_verdict'] = $v;
                $it['engineer_correction_note'] = trim($correctionNote);
                $it['engineer_reviewer'] = trim($reviewer);
                $it['engineer_reviewed_at'] = gmdate('c');
                $items[$idx] = $it;
                $updated = $it;
                break;
            }
        }
        if ($updated !== null) {
            $this->saveAll($items);
        }

        return $updated;
    }

    /**
     * Summarizes engineering time saved, engineer acceptance rate, and false assumptions across recorded incidents.
     *
     * @return array{
     *   total_incidents: int,
     *   total_minutes_saved: float,
     *   total_hours_saved: float,
     *   false_assumption_incidents: int,
     *   engineer_reviewed_count: int,
     *   engineer_accepted_count: int,
     *   engineer_corrected_count: int,
     *   engineer_acceptance_rate_pct: float
     * }
     */
    public function impactSummary(): array
    {
        $items = $this->loadAll();
        $mins = 0.0;
        $falseAssump = 0;
        $reviewed = 0;
        $accepted = 0;
        $corrected = 0;

        foreach ($items as $it) {
            $mins += (float) ($it['estimated_minutes_saved'] ?? 0.0);
            if (! empty($it['false_assumptions'])) {
                $falseAssump++;
            }
            $ev = strtolower((string) ($it['engineer_verdict'] ?? ''));
            if (in_array($ev, ['accepted', 'corrected', 'rejected'], true)) {
                $reviewed++;
                if ($ev === 'accepted') {
                    $accepted++;
                } elseif ($ev === 'corrected') {
                    $corrected++;
                }
            }
        }

        return [
            'total_incidents' => count($items),
            'total_minutes_saved' => round($mins, 1),
            'total_hours_saved' => round($mins / 60.0, 2),
            'false_assumption_incidents' => $falseAssump,
            'engineer_reviewed_count' => $reviewed,
            'engineer_accepted_count' => $accepted,
            'engineer_corrected_count' => $corrected,
            'engineer_acceptance_rate_pct' => $reviewed > 0 ? round(($accepted / $reviewed) * 100.0, 1) : 0.0,
        ];
    }

    /**
     * #10: Retrieves similar historical resolved incidents as investigative guidance
     * (explicitly preserving the separation between historical resolutions and current evidence).
     *
     * @param array{hardware?: string, firmware?: string, site?: string, category?: string, symptoms?: string} $queryContext
     * @return array<int, array{
     *   replay_id: string,
     *   similarity_pct: int,
     *   previous_incident: string,
     *   confirmed_resolution: string,
     *   matched_dimensions: array<int, string>,
     *   guidance_note: string
     * }>
     */
    public function findSimilarResolvedIncidents(array $queryContext, int $limit = 5): array
    {
        $items = $this->loadAll();
        if ($items === []) {
            return [];
        }

        $qHw = strtolower(trim((string) ($queryContext['hardware'] ?? '')));
        $qFw = strtolower(trim((string) ($queryContext['firmware'] ?? '')));
        $qSite = strtolower(trim((string) ($queryContext['site'] ?? '')));
        $qCat = strtolower(trim((string) ($queryContext['category'] ?? '')));
        $qTokens = array_values(array_unique(array_filter(
            preg_split('/[^a-z0-9]+/i', strtolower((string) ($queryContext['symptoms'] ?? ''))) ?: [],
            static fn (string $w): bool => strlen($w) >= 3
        )));

        $matches = [];
        foreach ($items as $it) {
            $res = trim((string) ($it['actual_resolution'] ?? $it['confirmed_root_cause'] ?? ''));
            if ($res === '') {
                continue;
            }
            $score = 0.0;
            $dims = [];

            if ($qHw !== '' && strtolower((string) ($it['hardware'] ?? '')) === $qHw) {
                $score += 0.30;
                $dims[] = 'hardware';
            }
            if ($qFw !== '' && strtolower((string) ($it['firmware'] ?? '')) === $qFw) {
                $score += 0.20;
                $dims[] = 'firmware';
            }
            if ($qSite !== '' && strtolower((string) ($it['site'] ?? '')) === $qSite) {
                $score += 0.20;
                $dims[] = 'site';
            }
            if ($qCat !== '' && strtolower((string) ($it['category'] ?? '')) === $qCat) {
                $score += 0.15;
                $dims[] = 'category';
            }
            if ($qTokens !== []) {
                $hay = strtolower((string) ($it['original_question'] ?? '').' '.(string) ($it['confirmed_root_cause'] ?? '').' '.(string) ($it['evidence_snapshot'] ?? ''));
                $hits = 0;
                foreach ($qTokens as $tk) {
                    if (str_contains($hay, $tk)) {
                        $hits++;
                    }
                }
                if ($hits > 0) {
                    $score += min(0.35, ($hits / count($qTokens)) * 0.35);
                    $dims[] = 'symptoms';
                }
            }

            $pct = (int) min(99, round($score * 100));
            if ($pct >= 25) {
                $matches[] = [
                    'replay_id' => (string) ($it['replay_id'] ?? ''),
                    'similarity_pct' => $pct,
                    'previous_incident' => (string) ($it['original_question'] ?? $it['confirmed_root_cause'] ?? ''),
                    'confirmed_resolution' => $res,
                    'matched_dimensions' => $dims,
                    'guidance_note' => 'Historical resolution guidance only — confirm against current live evidence before acting.',
                ];
            }
        }

        usort($matches, static fn (array $a, array $b): int => $b['similarity_pct'] <=> $a['similarity_pct']);

        return array_slice($matches, 0, max(1, $limit));
    }

    /** @param array<int, array<string, mixed>> $items */
    private function saveAll(array $items): void
    {
        $json = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($json)) {
            @file_put_contents($this->filePath, $json, LOCK_EX);
        }
    }
}
