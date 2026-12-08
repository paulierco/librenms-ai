<?php

declare(strict_types=1);

/**
 * MCP Protocol Regression, LLM Provider Compatibility & 10,000-Device Fleet Scale Tests (v2.21.0).
 */

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/McpClient.php';
require_once __DIR__.'/../src/Services/LlmClient.php';
require_once __DIR__.'/../src/Services/LanPathTracer.php';
require_once __DIR__.'/../src/Services/IncidentEngineService.php';
require_once __DIR__.'/../src/Services/EnterpriseDbGuard.php';
require_once __DIR__.'/../src/Services/PluginBridgeContract.php';
require_once __DIR__.'/../src/Services/SecurityGuardService.php';
require_once __DIR__.'/../src/Services/ToolExecutionException.php';
require_once __DIR__.'/../src/Services/WriteActionManager.php';
require_once __DIR__.'/../src/Services/ParallelToolExecutor.php';

use LibreNMS\Plugins\Ai\Services\EnterpriseDbGuard;
use LibreNMS\Plugins\Ai\Services\IncidentEngineService;
use LibreNMS\Plugins\Ai\Services\LanPathTracer;
use LibreNMS\Plugins\Ai\Services\LlmClient;
use LibreNMS\Plugins\Ai\Services\McpClient;
use LibreNMS\Plugins\Ai\Services\ParallelToolExecutor;
use LibreNMS\Plugins\Ai\Services\PluginBridgeContract;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

// 1. MCP Protocol Regression (JSON-RPC 2.0 + SSE Streamable HTTP)
$sseBody = "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":42,\"result\":{\"content\":[{\"type\":\"text\",\"text\":\"ok\"}]}}\n\n";
$parsedSse = McpClient::parseRpcBody('text/event-stream; charset=utf-8', $sseBody);
assert(($parsedSse['id'] ?? 0) === 42 && ($parsedSse['result']['content'][0]['text'] ?? '') === 'ok');

$jsonBody = '{"jsonrpc":"2.0","id":7,"result":{"tools":[{"name":"devices_list","inputSchema":{"type":"object"}}]}}';
$parsedJson = McpClient::parseRpcBody('application/json', $jsonBody);
assert(($parsedJson['result']['tools'][0]['name'] ?? '') === 'devices_list');
echo "PASS MCP protocol regression tests (JSON-RPC 2.0 & SSE)\n";

// 2. LLM Provider Compatibility (OpenAI-compatible, Anthropic Claude, Google Gemini)
assert(SettingsStore::normalizeProvider('openai_compatible') === SettingsStore::PROVIDER_OPENAI_COMPAT);
assert(SettingsStore::normalizeProvider('anthropic') === SettingsStore::PROVIDER_ANTHROPIC);
assert(SettingsStore::normalizeProvider('gemini') === SettingsStore::PROVIDER_GEMINI);

$complexSchema = [
    '$schema' => 'http://json-schema.org/draft-07/schema#',
    'title' => 'DeviceQuery',
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'device_id' => ['anyOf' => [['type' => 'integer'], ['type' => 'null']], 'default' => null],
        'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
    ],
];
$sanGemini = LlmClient::sanitizeSchema($complexSchema, true);
$sanOpenAi = LlmClient::sanitizeSchema($complexSchema, false);
assert(! isset($sanGemini['$schema'], $sanGemini['additionalProperties']) && ($sanGemini['properties']['device_id']['type'] ?? '') === 'integer');
assert(isset($sanOpenAi['properties']['tags']['type']) && $sanOpenAi['properties']['tags']['type'] === 'array');
echo "PASS LLM provider compatibility tests (OpenAI, Anthropic, Gemini)\n";

// 3. Fleet-Scale Performance Tests (10,000-device synthetic topology, pagination & incident clustering)
$t0 = microtime(true);

// 3a. 10,000-node graph BFS shortest path
$graph = [];
for ($i = 1; $i <= 10000; $i++) {
    $graph[$i] = [];
    if ($i > 1) {
        $parent = intdiv($i, 2);
        $graph[$i][] = ['to' => $parent];
        $graph[$parent][] = ['to' => $i];
    }
}
$path = LanPathTracer::shortestPathBfs($graph, 1, 9999, 20);
$bfsMs = (int) round((microtime(true) - $t0) * 1000);
assert(count($path) >= 10 && $path[0] === 1 && $path[count($path) - 1] === 9999 && $bfsMs < 1000);

// 3b. 10,000-item pagination slice
$t1 = microtime(true);
$items = range(1, 10000);
$page = PluginBridgeContract::paginate($items, 50, 9950);
$pgMs = (int) round((microtime(true) - $t1) * 1000);
assert($page['pagination']['returned'] === 50 && $page['pagination']['has_more'] === false && $pgMs < 200);

// 3c. 500-alert simultaneous outage clustering into 1 consolidated incident
$t2 = microtime(true);
$incDir = sys_get_temp_dir().'/lnms-ai-scale-'.bin2hex(random_bytes(4));
$incEng = new IncidentEngineService(null, $incDir);
$alerts = [];
$edges = [];
for ($d = 1; $d <= 500; $d++) {
    $alerts[] = [
        'alert_id' => 50000 + $d,
        'device_id' => $d,
        'hostname' => $d === 1 ? 'core-dist-01' : "access-sw-{$d}",
        'location' => 'Campus-HQ',
        'rule' => 'Device Down',
        'severity' => 'critical',
        'timestamp' => '2026-12-08 10:00:'.str_pad((string) ($d % 59), 2, '0', STR_PAD_LEFT),
    ];
    if ($d > 1) {
        $edges[] = ['local_device_id' => 1, 'remote_device_id' => $d];
    }
}
$reconciled = $incEng->reconcile($alerts, $edges);
$incMs = (int) round((microtime(true) - $t2) * 1000);
assert(count($reconciled['created_ids']) === 1 && $reconciled['open_count'] === 1 && $incMs < 1500);
@array_map('unlink', glob($incDir.'/*') ?: []);
@rmdir($incDir);

// 3d. Large 2,000-line switch config smart excerpting
$bigSwitchCfg = implode("\n", array_merge(
    ['system name "os6860n-core"', 'vlan 310 name "Corp-Data"'],
    array_fill(0, 1995, '! interface description padding'),
    ['ip bgp neighbor 10.0.0.1 remote-as 65001']
));
$ex = EnterpriseDbGuard::smartConfigExcerpt($bigSwitchCfg, 'bgp', 2000);
assert($ex['filtered'] === true && str_contains($ex['excerpt'], 'ip bgp neighbor 10.0.0.1') && strlen($ex['excerpt']) <= 2200);

echo "PASS Fleet-scale performance tests (10k-node BFS: {$bfsMs}ms, 500-device incident consolidation: {$incMs}ms)\n";

// 4. PHP-FPM Async HTTP Parallelism, Wall-Clock Deadlines & Orchestrator Wiring (P1 3.6)
$caps = ParallelToolExecutor::capabilities();
assert(isset($caps['sapi'], $caps['async_http_available'], $caps['cli_fork_available'], $caps['recommended_mode']));
assert($caps['async_http_available'] === function_exists('curl_multi_init'));

// Sequential path enforces hard batch wall-clock deadline (call 1 consumes 1.1s, call 2 skipped when batchTimeout=1s)
$seqCalls = [
    ['id' => 'c1', 'name' => 'slow_tool', 'arguments' => [], 'can_parallel' => false],
    ['id' => 'c2', 'name' => 'queued_tool', 'arguments' => [], 'can_parallel' => false],
];
$seqRes = ParallelToolExecutor::executeBatch($seqCalls, static function (array $c): array {
    usleep(1100000);

    return ['text' => 'ok', 'images' => [], 'isError' => false, 'truncated' => false];
}, 2, 1, false, 1);
assert($seqRes[0]['execution_mode'] === ParallelToolExecutor::MODE_SEQUENTIAL_BOUNDED);
assert($seqRes[0]['timed_out'] === true);
assert($seqRes[1]['timed_out'] === true && str_contains($seqRes[1]['text'], 'batch wall-clock timeout'));

// curl_multi async HTTP batch handles invalid/empty URLs gracefully & tags execution_mode
$httpRes = ParallelToolExecutor::executeHttpBatch([
    ['url' => '', 'method' => 'GET'],
    ['url' => '', 'method' => 'POST'],
], 2, 2);
assert(count($httpRes) === 2 && $httpRes[0]['execution_mode'] === ParallelToolExecutor::MODE_CURL_MULTI && $httpRes[0]['ok'] === false);

// Verify InvestigationOrchestrator::collect() delegates to ParallelToolExecutor
$orchSrc = (string) file_get_contents(__DIR__.'/../src/Services/InvestigationOrchestrator.php');
assert(str_contains($orchSrc, 'ParallelToolExecutor::executeBatch('));
echo "PASS PHP-FPM curl_multi async HTTP, hard wall-clock deadlines & orchestrator parallel wiring\n";
echo "All protocol & scale tests passed.\n";
