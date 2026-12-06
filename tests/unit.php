<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/McpClient.php';
require_once __DIR__.'/../src/Services/LlmClient.php';
require_once __DIR__.'/../src/Services/AiAgentService.php';

use LibreNMS\Plugins\Ai\Services\AiAgentService;
use LibreNMS\Plugins\Ai\Services\LlmClient;
use LibreNMS\Plugins\Ai\Services\McpClient;
use LibreNMS\Plugins\Ai\Services\SettingsStore;

// 1. SettingsStore normalization
assert(SettingsStore::normalizeProvider('anthropic') === SettingsStore::PROVIDER_ANTHROPIC);
assert(SettingsStore::normalizeProvider('GEMINI') === SettingsStore::PROVIDER_GEMINI);
assert(SettingsStore::normalizeProvider('unknown') === SettingsStore::PROVIDER_OPENAI_COMPAT);
assert(SettingsStore::normalizeFilterMode('all') === SettingsStore::FILTER_ALL);
assert(SettingsStore::normalizeFilterMode('other') === SettingsStore::FILTER_SMART);
echo "PASS SettingsStore normalization\n";

// 2. McpClient URL normalization
assert(McpClient::normalizeUrl('http://192.168.4.146:8220') === 'http://192.168.4.146:8220/mcp');
assert(McpClient::normalizeUrl('http://192.168.4.146:8220/mcp/') === 'http://192.168.4.146:8220/mcp');
assert(McpClient::normalizeUrl('') === '');
echo "PASS McpClient URL normalization\n";

// 3. McpClient SSE & JSON RPC body parsing
$sse = "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{\"serverInfo\":{\"name\":\"LibreNMS MCP Server\",\"version\":\"1.13.0\"}}}\n\n";
$parsedSse = McpClient::parseRpcBody('text/event-stream', $sse);
assert(($parsedSse['result']['serverInfo']['name'] ?? '') === 'LibreNMS MCP Server');

$json = '{"jsonrpc":"2.0","id":2,"result":{"tools":[]}}';
$parsedJson = McpClient::parseRpcBody('application/json', $json);
assert(is_array($parsedJson['result']['tools'] ?? null));
echo "PASS McpClient SSE and JSON parsing\n";

// 4. LlmClient schema sanitization
$rawSchema = [
    '$schema' => 'http://json-schema.org/draft-07/schema#',
    'title' => 'Test',
    'type' => 'object',
    'additionalProperties' => false,
    'properties' => [
        'device_id' => [
            'anyOf' => [
                ['type' => 'integer'],
                ['type' => 'null'],
            ],
            'default' => null,
        ],
    ],
];
$cleanGemini = LlmClient::sanitizeSchema($rawSchema, true);
assert(! isset($cleanGemini['$schema']));
assert(! isset($cleanGemini['additionalProperties']));
assert(($cleanGemini['properties']['device_id']['type'] ?? '') === 'integer');
echo "PASS LlmClient schema sanitization\n";

// 5. AiAgentService smart tool selection
$fakeTools = [];
for ($i = 0; $i < 50; $i++) {
    $fakeTools[] = ['name' => 'misc_tool_'.$i, 'description' => 'Misc'];
}
$fakeTools[] = ['name' => 'oxidized_config_get', 'description' => 'Get oxidized config'];
$fakeTools[] = ['name' => 'alerts_get', 'description' => 'Get alerts'];
$selected = AiAgentService::selectToolsForQuery($fakeTools, 'Check oxidized config and alerts', [], 20);
$selectedNames = array_map(static fn (array $t): string => $t['name'], $selected);
assert(count($selected) === 20);
assert(in_array('oxidized_config_get', $selectedNames, true));
assert(in_array('alerts_get', $selectedNames, true));
echo "PASS AiAgentService smart tool selection\n";

echo "All unit tests passed.\n";
