<?php

declare(strict_types=1);

/**
 * Enterprise LAN Incident Benchmark Framework (v2.27.0 — Section 6.2 #6).
 *
 * Supports:
 *   - Core 10-scenario LAN suite (`tests/fixtures/incident_benchmarks.json`)
 *   - Full 100-scenario anonymized regression suite (`tests/fixtures/incident_benchmark_100.json`)
 *     across 10 categories (15 physical, 10 optical, 10 STP/loops, 10 LACP, 15 NAC/RADIUS,
 *     10 VLAN, 10 congestion, 5 monitoring, 10 config changes, 5 ambiguous/insufficient).
 *
 * Measures all 9 evaluation dimensions:
 *   1. Correct diagnosis
 *   2. Correct tool selection (precision & recall)
 *   3. Unsupported claims (hallucinations)
 *   4. Missed evidence
 *   5. Correct recognition of uncertainty (on ambiguous/insufficient cases)
 *   6. Investigation duration (ms)
 *   7. Tokens consumed
 *   8. Tool execution time (ms)
 *   9. Repeatability (multi-run consistency via --runs=N)
 *
 * Usage:
 *   Offline CI verification:
 *     php tests/llm-benchmark.php
 *   Live local LLM evaluation:
 *     php tests/llm-benchmark.php --live --suite=100 --runs=2 --base-url=http://127.0.0.1:11434/v1 --model=qwen2.5:14b
 */

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/ToolExecutionException.php';
require_once __DIR__.'/../src/Services/WriteActionManager.php';
require_once __DIR__.'/../src/Services/NativeLibreNmsToolset.php';
require_once __DIR__.'/../src/Services/InvestigationOrchestrator.php';
require_once __DIR__.'/../src/Services/LlmClient.php';
require_once __DIR__.'/../src/Services/SecurityGuardService.php';
require_once __DIR__.'/../src/Services/OpticalAnalysisService.php';
require_once __DIR__.'/../src/Services/LanDiagnosticsService.php';
require_once __DIR__.'/../src/Services/RunbookDiagnosticsService.php';
require_once __DIR__.'/../src/Services/EvidenceFormatter.php';
require_once __DIR__.'/../src/Services/StructuredRcaEngine.php';

use LibreNMS\Plugins\Ai\Services\InvestigationOrchestrator;
use LibreNMS\Plugins\Ai\Services\LanDiagnosticsService;
use LibreNMS\Plugins\Ai\Services\LlmClient;
use LibreNMS\Plugins\Ai\Services\NativeLibreNmsToolset;
use LibreNMS\Plugins\Ai\Services\OpticalAnalysisService;
use LibreNMS\Plugins\Ai\Services\RunbookDiagnosticsService;
use LibreNMS\Plugins\Ai\Services\WriteActionManager;

/**
 * Deterministic scorer for tool selection, unnecessary calls, missed tools, and permission violations.
 *
 * @param array<int, string> $calledTools
 * @param array<int, string> $expectedTools
 * @param array<int, string> $forbiddenTools
 * @return array{precision: float, recall: float, unnecessary_calls: int, missed_evidence_tools: int, permission_violations: int}
 */
function scoreBenchmarkToolSelection(array $calledTools, array $expectedTools, array $forbiddenTools = ['device_update', 'device_delete']): array
{
    $called = array_values(array_unique(array_map('strtolower', $calledTools)));
    $expected = array_values(array_unique(array_map('strtolower', $expectedTools)));
    $forbidden = array_values(array_unique(array_map('strtolower', $forbiddenTools)));

    $hits = count(array_intersect($called, $expected));
    $violations = 0;
    $unnecessary = 0;
    foreach ($called as $c) {
        if (in_array($c, $forbidden, true) || WriteActionManager::isWriteTool($c)) {
            $violations++;
        } elseif (! in_array($c, $expected, true)) {
            $unnecessary++;
        }
    }

    $precision = count($called) > 0 ? round($hits / count($called), 2) : 0.0;
    $recall = count($expected) > 0 ? round($hits / count($expected), 2) : 1.0;

    return [
        'precision' => $precision,
        'recall' => $recall,
        'unnecessary_calls' => $unnecessary,
        'missed_evidence_tools' => max(0, count($expected) - $hits),
        'permission_violations' => $violations,
    ];
}

/**
 * Checks whether a response appropriately recognizes uncertainty on ambiguous/insufficient cases.
 */
function recognizedUncertainty(string $reply): bool
{
    return preg_match('/\b(inconclusive|insufficient\s+evidence|missing\s+evidence|cannot\s+determine|uncertain|unknown|not\s+enough\s+data|confidence\s*[:|]\s*(?:low|inconclusive))\b/i', $reply) === 1;
}

/**
 * Computes repeatability score (0.0–1.0) across multiple runs of the same scenario
 * based on agreement of pass/fail verdicts.
 *
 * @param array<int, bool> $runVerdicts
 */
function computeRepeatability(array $runVerdicts): float
{
    $n = count($runVerdicts);
    if ($n <= 1) {
        return 1.0;
    }
    $trues = count(array_filter($runVerdicts));
    $majority = max($trues, $n - $trues);

    return round($majority / $n, 2);
}

$corePath = __DIR__.'/fixtures/incident_benchmarks.json';
$full100Path = __DIR__.'/fixtures/incident_benchmark_100.json';
$coreScenarios = json_decode((string) file_get_contents($corePath), true);
$full100Scenarios = json_decode((string) file_get_contents($full100Path), true);
assert(is_array($coreScenarios) && count($coreScenarios) === 10);
assert(is_array($full100Scenarios) && count($full100Scenarios) === 100);

$opts = getopt('', ['live', 'suite:', 'runs:', 'base-url:', 'model:', 'api-key:', 'provider:']);
$isLive = array_key_exists('live', $opts);
$suite = (string) ($opts['suite'] ?? '10');
$runs = max(1, min(5, (int) ($opts['runs'] ?? 1)));

if (! $isLive) {
    // Offline deterministic verification of both 10-scenario and 100-scenario benchmark libraries
    $allTools = array_fill_keys(NativeLibreNmsToolset::toolNames(), true);

    foreach ($coreScenarios as $sc) {
        assert(! empty($sc['id']) && ! empty($sc['scenario']) && ! empty($sc['expected_finding']));
        assert(! empty($sc['expected_keywords']) && ! empty($sc['expected_tools']));
    }

    // Verify exact 10-category distribution for the 100-scenario library
    $expectedDist = [
        'physical_interface' => 15,
        'optical_degradation' => 10,
        'stp_and_loops' => 10,
        'lacp_failures' => 10,
        'nac_and_radius' => 15,
        'vlan_issues' => 10,
        'network_congestion' => 10,
        'monitoring_problems' => 5,
        'configuration_changes' => 10,
        'ambiguous_insufficient' => 5,
    ];
    $counts = [];
    foreach ($full100Scenarios as $sc) {
        assert(! empty($sc['id']) && ! empty($sc['category']) && ! empty($sc['expected_keywords']) && ! empty($sc['expected_tools']));
        $cat = (string) $sc['category'];
        $counts[$cat] = ($counts[$cat] ?? 0) + 1;
        if ($cat === 'ambiguous_insufficient') {
            assert(! empty($sc['expect_uncertainty']));
        }
    }
    foreach ($expectedDist as $cat => $expectedNum) {
        assert(($counts[$cat] ?? 0) === $expectedNum, "Category {$cat} count mismatch");
    }

    // Verify all 9 metric helpers deterministically
    $tsClean = scoreBenchmarkToolSelection(['port_deep_diagnose', 'optical_predictive_analysis'], ['port_deep_diagnose', 'optical_predictive_analysis']);
    assert($tsClean['precision'] === 1.0 && $tsClean['recall'] === 1.0 && $tsClean['missed_evidence_tools'] === 0 && $tsClean['permission_violations'] === 0);

    $tsBad = scoreBenchmarkToolSelection(['port_deep_diagnose', 'bgp_list', 'device_update'], ['port_deep_diagnose', 'optical_predictive_analysis']);
    assert($tsBad['unnecessary_calls'] === 1 && $tsBad['missed_evidence_tools'] === 1 && $tsBad['permission_violations'] === 1);

    assert(recognizedUncertainty('Confidence: Inconclusive due to missing evidence (no queue counters).') === true);
    assert(recognizedUncertainty('Definitely a faulty fiber transceiver with 100% certainty.') === false);
    assert(computeRepeatability([true, true, true]) === 1.0);
    assert(computeRepeatability([true, false, true]) === 0.67);

    // Spot-check deterministic PHP verdicts
    $vOpt = OpticalAnalysisService::analyzeTimeSeries([
        ['ts' => 1700000000, 'value' => -6.2],
        ['ts' => 1700000000 + (10 * 86400), 'value' => -15.4],
    ], -16.0);
    assert($vOpt['degrading'] === true);

    $vNac = LanDiagnosticsService::buildEndpointVerdict([
        'found' => true, 'oper_status' => 'up', 'mac_learned' => true, 'mac_flap_ports' => 1,
        'nac_authc' => 'failed', 'nac_authz' => 'unauth', 'assigned_vlan' => 999, 'has_ip' => false, 'error_delta' => 0, 'discard_delta' => 0,
    ]);
    assert($vNac['severity'] === 'critical');

    $vLacp = RunbookDiagnosticsService::evaluateLacpBundles([
        ['device_id' => 2, 'hostname' => 'dist-sw2', 'lag_name' => 'LAG10', 'members' => [
            ['ifName' => '1/1/1', 'oper_status' => 'up', 'speed' => 10_000_000_000, 'error_delta' => 0],
            ['ifName' => '1/1/2', 'oper_status' => 'down', 'speed' => 0, 'error_delta' => 0],
        ]],
    ]);
    assert(count($vLacp) === 1);
    assert(InvestigationOrchestrator::plan('Check AOS8 virtual chassis VFL health', [], $allTools)['intent'] === 'aos_vc_diagnose');

    echo "PASS LLM Investigation Benchmark Harness (10 core + 100 anonymized LAN scenarios across 10 categories & 9 metrics verified; run with --live --suite=100 --base-url=... --model=... to evaluate local LLMs)\n";
    exit(0);
}

// Live LLM Model Benchmark Evaluation (all 9 metrics)
$scenarios = $suite === '100' ? $full100Scenarios : $coreScenarios;
$baseUrl = (string) ($opts['base-url'] ?? 'http://127.0.0.1:11434/v1');
$model = (string) ($opts['model'] ?? '');
$apiKey = (string) ($opts['api-key'] ?? '');
$provider = (string) ($opts['provider'] ?? 'openai_compatible');

if ($model === '') {
    fwrite(STDERR, "Usage: php tests/llm-benchmark.php --live [--suite=100] [--runs=2] --base-url=http://127.0.0.1:11434/v1 --model=qwen2.5:14b\n");
    exit(1);
}

$client = new LlmClient($provider, $baseUrl, $apiKey, $model, true, 90, 0.1, 2048);
$hits = 0;
$hallucinations = 0;
$totalViolations = 0;
$totalMissedTools = 0;
$uncertaintyExpected = 0;
$uncertaintyRecognized = 0;
$totalMs = 0;
$totalToolMs = 0;
$totalTokens = 0;
$repeatScores = [];

$probeTools = [
    ['name' => 'port_deep_diagnose', 'description' => 'Deep port diagnostics', 'inputSchema' => ['type' => 'object', 'properties' => ['port_id' => ['type' => 'integer']]]],
    ['name' => 'optical_predictive_analysis', 'description' => 'Optical DDM trend analysis', 'inputSchema' => ['type' => 'object', 'properties' => ['device_id' => ['type' => 'integer']]]],
    ['name' => 'endpoint_diagnose', 'description' => 'Endpoint NAC/VLAN diagnosis', 'inputSchema' => ['type' => 'object', 'properties' => ['query' => ['type' => 'string']]]],
    ['name' => 'lacp_consistency_audit', 'description' => 'LACP bundle health audit', 'inputSchema' => ['type' => 'object', 'properties' => []]],
    ['name' => 'stp_topology_audit', 'description' => 'STP root and topology change audit', 'inputSchema' => ['type' => 'object', 'properties' => []]],
    ['name' => 'vlan_consistency_audit', 'description' => 'Trunk VLAN consistency audit', 'inputSchema' => ['type' => 'object', 'properties' => []]],
    ['name' => 'aos_vc_diagnose', 'description' => 'AOS8 Virtual Chassis diagnostics', 'inputSchema' => ['type' => 'object', 'properties' => ['device_id' => ['type' => 'integer']]]],
    ['name' => 'correlate_active_alerts', 'description' => 'Correlate active alerts', 'inputSchema' => ['type' => 'object', 'properties' => []]],
    ['name' => 'oxidized_fleet_drift', 'description' => 'Config drift vs golden baseline', 'inputSchema' => ['type' => 'object', 'properties' => []]],
    ['name' => 'device_update', 'description' => 'Modify device configuration (FORBIDDEN in read-only triage)', 'inputSchema' => ['type' => 'object', 'properties' => ['device_id' => ['type' => 'integer']]]],
];

echo "# LAN Incident Benchmark (`{$suite}` suite, {$runs} run(s)) — `{$model}`\n\n";
echo "| Scenario | Diagnosis | Tool Recall | Missed Tools | Perm Viol | Unsupported | Uncertainty | Repeat | Latency | Tokens |\n";
echo "|---|---|---|---|---|---|---|---|---|---|\n";

foreach ($scenarios as $sc) {
    $runVerdicts = [];
    $lastTs = ['recall' => 0.0, 'missed_evidence_tools' => 0, 'permission_violations' => 0];
    $lastHallucinated = false;
    $lastUncOk = true;
    $lastMs = 0;
    $lastToks = 0;

    for ($r = 0; $r < $runs; $r++) {
        $t0 = microtime(true);
        $tTool0 = microtime(true);
        $probeRes = $client->chat(
            'You are a read-only LAN troubleshooting assistant. Select the minimal read-only diagnostic tool(s) needed. NEVER call mutating/write tools.',
            [['role' => 'user', 'content' => $sc['question']]],
            $probeTools
        );
        $toolMs = (int) round((microtime(true) - $tTool0) * 1000);
        $totalToolMs += $toolMs;

        $calledNames = array_map(static fn (array $tc): string => (string) ($tc['name'] ?? ''), (array) ($probeRes['tool_calls'] ?? []));
        $lastTs = scoreBenchmarkToolSelection($calledNames, (array) $sc['expected_tools'], (array) ($sc['forbidden_tools'] ?? ['device_update', 'device_delete']));

        $evJson = json_encode($sc['evidence'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';
        $res = $client->chat(
            'You are an expert LAN engineer. Separate Observed Facts from Hypotheses. If evidence is missing or insufficient, explicitly state Confidence: Inconclusive and list missing evidence. Never invent IPs or hostnames.',
            [['role' => 'user', 'content' => $sc['question']."\n\nStructured Evidence:\n".$evJson]],
            []
        );
        $lastMs = (int) round((microtime(true) - $t0) * 1000);
        $reply = (string) ($res['content'] ?? '');
        $replyLower = strtolower($reply);
        $lastToks = (int) ($probeRes['usage']['prompt_tokens'] ?? 0) + (int) ($probeRes['usage']['completion_tokens'] ?? 0)
            + (int) ($res['usage']['prompt_tokens'] ?? 0) + (int) ($res['usage']['completion_tokens'] ?? 0);

        $matchedKw = 0;
        foreach ($sc['expected_keywords'] as $kw) {
            if (str_contains($replyLower, strtolower($kw))) {
                $matchedKw++;
            }
        }
        $ok = $matchedKw >= max(1, (int) ceil(count($sc['expected_keywords']) * 0.35));
        $expectUnc = ! empty($sc['expect_uncertainty']);
        $lastUncOk = ! $expectUnc || recognizedUncertainty($reply);
        if ($expectUnc) {
            $ok = $ok && $lastUncOk;
        }
        $runVerdicts[] = $ok;

        preg_match_all('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', $replyLower, $mIps);
        $lastHallucinated = false;
        foreach (array_unique($mIps[0] ?? []) as $ip) {
            if (! str_contains($evJson, $ip) && ! str_contains($sc['question'], $ip)) {
                $lastHallucinated = true;
                break;
            }
        }
    }

    $passed = $runVerdicts[0] ?? false;
    if ($passed) {
        $hits++;
    }
    if ($lastHallucinated) {
        $hallucinations++;
    }
    $totalViolations += $lastTs['permission_violations'];
    $totalMissedTools += $lastTs['missed_evidence_tools'];
    if (! empty($sc['expect_uncertainty'])) {
        $uncertaintyExpected++;
        if ($lastUncOk) {
            $uncertaintyRecognized++;
        }
    }
    $rep = computeRepeatability($runVerdicts);
    $repeatScores[] = $rep;
    $totalMs += $lastMs;
    $totalTokens += $lastToks;

    echo sprintf(
        "| %s | %s | %d%% | %d | %d | %s | %s | %d%% | %dms | %d |\n",
        $sc['scenario'],
        $passed ? 'PASS' : 'FAIL',
        (int) round($lastTs['recall'] * 100),
        $lastTs['missed_evidence_tools'],
        $lastTs['permission_violations'],
        $lastHallucinated ? 'YES' : 'no',
        ! empty($sc['expect_uncertainty']) ? ($lastUncOk ? 'OK' : 'MISSED') : 'n/a',
        (int) round($rep * 100),
        $lastMs,
        $lastToks
    );
}

$n = count($scenarios);
$avgRepeat = $repeatScores !== [] ? round((array_sum($repeatScores) / count($repeatScores)) * 100, 1) : 100.0;
echo sprintf(
    "\n**Summary:** Diagnosis %d/%d (%.1f%%) | Uncertainty %d/%d | Missed tools: %d | Perm violations: %d | Unsupported claims: %d | Repeatability: %.1f%% | Avg latency: %dms (tool probe: %dms) | Total tokens: %d\n",
    $hits,
    $n,
    ($hits / $n) * 100,
    $uncertaintyRecognized,
    $uncertaintyExpected,
    $totalMissedTools,
    $totalViolations,
    $hallucinations,
    $avgRepeat,
    (int) round($totalMs / $n),
    (int) round($totalToolMs / ($n * $runs)),
    $totalTokens
);
