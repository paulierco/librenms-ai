<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Ai\Services;

use Throwable;

/**
 * Orchestrates the multi-step AI + LibreNMS-MCP tool-calling loop.
 * Strictly read-only, collects transparent tool execution traces and any
 * returned graph images, and supports smart tool selection for 77+ MCP tools.
 */
final class AiAgentService
{
    public const MODE_QUICK = 'quick';
    public const MODE_INVESTIGATE = 'investigate';
    public const MODE_DEEP = 'deep';

    /**
     * Resolves one of the three UI Investigation Modes (v2.19.0 — Section 10).
     *
     * @return array{mode: string, label: string, max_steps: int, routing_hint: string}
     */
    public static function resolveInvestigationMode(?string $mode): array
    {
        return match (strtolower(trim((string) $mode))) {
            self::MODE_QUICK => [
                'mode' => self::MODE_QUICK,
                'label' => 'Quick Ask',
                'max_steps' => 3,
                'routing_hint' => 'fast',
            ],
            self::MODE_DEEP => [
                'mode' => self::MODE_DEEP,
                'label' => 'Deep Analysis',
                'max_steps' => 12,
                'routing_hint' => 'strong_reasoning',
            ],
            default => [
                'mode' => self::MODE_INVESTIGATE,
                'label' => 'Investigate',
                'max_steps' => 8,
                'routing_hint' => 'balanced',
            ],
        };
    }

    /** Core tools always available in smart filter mode. */
    private const CORE_TOOLS = [
        'alerts_get',
        'alert_get_by_id',
        'alert_rules_list',
        'alert_rule_get',
        'devices_list',
        'device_get',
        'device_ports',
        'device_availability',
        'device_outages',
        'device_maintenance_status',
        'logs_eventlog',
        'logs_syslog',
        'logs_alertlog',
        'oxidized_list',
        'oxidized_config_get',
        'oxidized_config_search',
        'ports_search',
        'port_get',
        'sensors_list',
        'bgp_list',
        'ospf_list',
        'device_graph',
        'port_graph',
        'sensor_graph',
    ];

    /** Keyword -> tool prefix/substring boosts for smart tool selection. */
    private const KEYWORD_GROUPS = [
        'oxidized|config|running|backup|diff|startup|ios|junos|forti|eos|migrate|translate|upgrade' => ['oxidized'],
        'alert|alarm|rule|template|trigger|down|critical|warning|diagnose' => ['alert', 'outage', 'availability'],
        'bgp|peer|asn|prefix|neighbor' => ['bgp', 'routing', 'vrf'],
        'ospf|area|lsa|route|routing|vrf|ipsec' => ['ospf', 'vrf', 'routing', 'ipsec'],
        'mac|fdb|arp|ip|vlan|switch|trunk|lldp|cdp|link|neighbor|topology|diagram|mermaid|blast|nac|802\.1x|dot1x|unp|supplicant|mab|radius' => ['arp', 'fdb', 'vlan', 'link', 'ip_', 'port', 'nac'],
        'graph|chart|plot|traffic|bandwidth|utilization|bps|pps|cpu|mem' => ['graph', 'port', 'sensor', 'device'],
        'bill|billing|quota|percentile|95th' => ['bill'],
        'sensor|temp|fan|power|voltage|psu|optical|sfp|transceiver|health' => ['sensor', 'health', 'inventory'],
        'service|nagios|check|http|ping|icmp|poller' => ['service', 'poller', 'system'],
        'group|location|site|rack|inventory|serial|model|hardware' => ['group', 'location', 'inventory', 'nautobot'],
        'log|syslog|event|auth|login|audit|graylog' => ['log', 'graylog'],
        'nautobot|sot|source of truth|circuit|cable|tenant|contact|contract|drift' => ['nautobot'],
        'akvorado|netflow|sflow|ipfix|flow|talker|top talker|as|asn' => ['akvorado'],
        'semaphore|ansible|playbook|template|automation|task|job' => ['semaphore', 'change_snapshot'],
        'pre-change|post-change|change validat|snapshot|rollback|before change|after change' => ['change_snapshot', 'semaphore', 'oxidized_diff'],
        'mtr|path|hop|packet loss|rtt|jitter|vantage|traceroute|dscp|qos|sla|route flip|mesh|pmtud' => ['mtr', 'net_traceroute'],
        'webssh|ssh session|transcript|jump host|bastion|snippet' => ['webssh'],
        'plugin|installed' => ['plugin_'],
        'poller|slow|mysql|mariadb|database|db|innodb|lock|bloat|daily|update|git|disk|queue|failed_jobs|performance|librenms|health' => ['self_'],
        'web|search|cve|advisory|internet|online|kb|firmware|bug|oid|mib|google|lookup' => ['web_search'],
        'ssh|cli|show|display|unp|ddm|radius|transceiver|diagnose|switch|router' => ['device_ssh_show'],
        'capacity|forecast|optic|sfp|saturat|margin|preventive|storage|disk|mempool' => ['fleet_capacity_scan'],
        'postmortem|fatigue|noisy|noise|blind|audit|cluster|pattern|flood' => ['alert_noise_audit', 'log_pattern_cluster', 'oxidized_diff', 'oxidized_versions'],
        'blast|radius|impact|dependency|downstream|smartscape|hop' => ['blast_radius', 'links_list'],
        'security|cve|snmpv1|snmpv2|hardening|compliance|posture|playbook|ansible|maintenance|compare' => ['fleet_security_scan', 'oxidized_config_get', 'oxidized_diff', 'blast_radius'],
        'storm|correlat|cluster|root cause|symptom|incident|inc-ai|servicenow|handover|pir|post-incident|recurring' => ['correlate_active_alerts', 'blast_radius', 'incident_'],
        'recommend|coverage|gap|blind spot|monitor|missing alert' => ['alert_rule_coverage_gap', 'alert_noise_audit'],
        'regression|change|reboot|upgrade|after change' => ['change_impact_correlation', 'oxidized_diff', 'oxidized_versions'],
        'drift|baseline|golden|inconsistent|standard' => ['oxidized_fleet_drift', 'oxidized_config_get'],
        'ping|traceroute|reachable|unreachable|dns|resolve|hop|latency' => ['net_ping', 'net_traceroute', 'net_dns_lookup'],
        'locate|where is|find mac|find ip|endpoint|client|who is|switchport|forescout|bluecat|dhcp' => ['client_locate', 'endpoint_diagnose', 'lan_path_trace', 'nac_list', 'fdb_search', 'arp_search'],
        'lan path|path trace|forwarding path|between|stp|lacp|tagged|untagged|vlan mismatch|vlan audit|ot vlan' => ['lan_path_trace', 'vlan_consistency_audit', 'links_list', 'vlans_list'],
        'port diagnose|port-diagnose|poe|duplex|discard|flap|crc' => ['port_deep_diagnose', 'port_graph'],
        'aos|aos6|aos8|omniswitch|virtual chassis|vfl|split-brain|certified|working|unp' => ['aos_vc_diagnose', 'oxidized_config_get', 'sensors_list'],
        'broadcast|multicast|storm|loop|mac flap|topology change|bpdu' => ['storm_loop_investigate', 'mac_flapping_audit', 'stp_topology_audit', 'log_pattern_cluster'],
        'site-health|site health|stp-audit|stp|root bridge|lacp-audit|lacp|poe-audit|poe|find-similar' => ['site_health_audit', 'stp_topology_audit', 'lacp_consistency_audit', 'poe_fleet_audit', 'incident_find_similar'],
        'optic|sfp|qsfp|transceiver|dbm|fiber|deteriorat|predictive|attenuation|fluctuat' => ['optical_predictive_analysis', 'sensors_list', 'sensor_graph'],
    ];

    /**
     * @param array<string, McpClient> $extraMcpClients Map of server slug => McpClient
     * @param array<string, mixed> $userPrefs Per-user preferences (response_style, personal_rules)
     */
    public function __construct(
        private readonly ?McpClient $mcp,
        private readonly LlmClient $llm,
        private readonly int $maxSteps = 8,
        private readonly int $maxToolChars = 14000,
        private readonly string $toolFilterMode = SettingsStore::FILTER_SMART,
        private readonly string $systemPrompt = SettingsStore::DEFAULT_SYSTEM_PROMPT,
        private readonly ?PluginBridgeManager $pluginBridge = null,
        private readonly array $extraMcpClients = [],
        private readonly string $knowledgeRules = '',
        private readonly array $userPrefs = [],
        private readonly int $userId = 0,
        private readonly ?SelfDiagnosticsService $selfDiagnostics = null,
        private readonly bool $canWrite = false,
        private readonly bool $requireWriteConfirmation = true,
        private readonly bool $blockDestructive = true,
        private readonly string $username = '',
        private readonly string $dataBackend = SettingsStore::BACKEND_NATIVE_FIRST,
        private readonly ?NativeLibreNmsToolset $nativeTools = null,
        private readonly ?WebSearchService $webSearch = null,
        private readonly ?DeviceSshService $deviceSsh = null,
        private readonly string $personaInstructions = '',
        private readonly bool $enableMemories = true,
        private readonly bool $isAdmin = false,
        private readonly ?NetworkDiagService $netDiag = null,
    ) {
    }

    public static function fromSettings(mixed $user = null, ?string $modelProfileId = null, array $userPrefs = [], ?string $personaId = null): self
    {
        return self::fromSettingsForQuery($user, '', [], $modelProfileId, $userPrefs, $personaId);
    }

    /**
     * Builds an AiAgentService with optional Automatic Model Routing (Section 4.3)
     * when $modelProfileId === 'auto'.
     *
     * @param array<string, mixed> $pageContext
     * @param array<string, mixed> $userPrefs
     */
    public static function fromSettingsForQuery(
        mixed $user = null,
        string $question = '',
        array $pageContext = [],
        ?string $modelProfileId = null,
        array $userPrefs = [],
        ?string $personaId = null,
        ?string $investigationMode = null
    ): self {
        $modeSpec = self::resolveInvestigationMode($investigationMode);
        $persona = SettingsStore::findPersona($personaId);
        $rawProfile = ($modelProfileId !== null && $modelProfileId !== '' && $modelProfileId !== 'default')
            ? $modelProfileId
            : (($persona !== null && ! empty($persona['model_profile']))
                ? (string) $persona['model_profile']
                : (string) ($userPrefs['default_model_profile'] ?? 'default'));

        $effectiveProfile = $rawProfile;
        if ($rawProfile === 'auto' && trim($question) !== '') {
            $allCfg = SettingsStore::all();
            $routeQuery = $modeSpec['mode'] === self::MODE_DEEP
                ? 'deep outage root cause '.$question
                : ($modeSpec['mode'] === self::MODE_QUICK ? 'find device quick '.$question : $question);
            $routed = ModelRouterService::route($routeQuery, (array) ($allCfg['model_profiles'] ?? []), $pageContext);
            $effectiveProfile = $routed['profile_id'] ?? 'default';
        }
        $cfg = SettingsStore::resolveLlmConfig($effectiveProfile);
        $bridge = ! empty($cfg['enable_plugin_bridges']) ? new PluginBridgeManager($user) : null;
        $selfDiag = ! empty($cfg['enable_self_diagnostics']) ? new SelfDiagnosticsService($user) : null;
        $webSearch = ! empty($cfg['enable_web_search']) ? WebSearchService::fromSettings($cfg) : null;
        $netDiag = ! empty($cfg['enable_net_diag']) ? new NetworkDiagService($user) : null;
        $sshSvc = ! empty($cfg['enable_ssh_runner']) ? DeviceSshService::fromSettings($user, $cfg) : null;
        if ($sshSvc !== null && ! $sshSvc->isReady()) {
            $sshSvc = null;
        }
        $dataBackend = SettingsStore::normalizeDataBackend((string) ($cfg['data_backend'] ?? SettingsStore::BACKEND_NATIVE_FIRST));
        $nativeTools = $dataBackend !== SettingsStore::BACKEND_MCP_ONLY ? new NativeLibreNmsToolset($user) : null;
        $mcpClient = ($dataBackend !== SettingsStore::BACKEND_NATIVE_ONLY && trim((string) ($cfg['mcp_url'] ?? '')) !== '')
            ? McpClient::fromSettings($cfg)
            : null;

        $userId = 0;
        $username = '';
        if ($user !== null) {
            $userId = isset($user->user_id) ? (int) $user->user_id : (int) ($user->getAuthIdentifier() ?? 0);
            $username = (string) ($user->username ?? ('user_'.$userId));
        }

        $extraClients = [];
        foreach ((array) ($cfg['extra_mcp_servers'] ?? []) as $srv) {
            if (! is_array($srv) || empty($srv['slug']) || empty($srv['url'])) {
                continue;
            }
            $extraClients[(string) $srv['slug']] = new McpClient(
                url: McpClient::normalizeUrl((string) $srv['url']),
                bearerToken: (string) ($srv['bearer_token'] ?? ''),
                verifySsl: (bool) ($srv['verify_ssl'] ?? true),
                timeout: max(5, min(60, (int) ($cfg['mcp_timeout'] ?? 30))),
            );
        }

        return new self(
            mcp: $mcpClient,
            llm: LlmClient::fromSettings($cfg),
            maxSteps: $investigationMode !== null ? $modeSpec['max_steps'] : (int) ($cfg['max_tool_steps'] ?? 8),
            maxToolChars: (int) ($cfg['max_tool_chars'] ?? 14000),
            toolFilterMode: (string) ($cfg['tool_filter_mode'] ?? SettingsStore::FILTER_SMART),
            systemPrompt: (string) ($cfg['system_prompt'] ?? SettingsStore::DEFAULT_SYSTEM_PROMPT),
            pluginBridge: $bridge,
            extraMcpClients: $extraClients,
            knowledgeRules: trim((string) ($cfg['knowledge_rules'] ?? '')),
            userPrefs: $userPrefs,
            userId: $userId,
            selfDiagnostics: $selfDiag,
            canWrite: SettingsStore::canUserWrite($user),
            requireWriteConfirmation: (bool) ($cfg['require_write_confirmation'] ?? true),
            blockDestructive: (bool) ($cfg['block_destructive_deletes'] ?? true),
            username: $username,
            dataBackend: $dataBackend,
            nativeTools: $nativeTools,
            webSearch: $webSearch,
            deviceSsh: $sshSvc,
            personaInstructions: $persona !== null ? trim((string) ($persona['instructions'] ?? '')) : '',
            enableMemories: (bool) ($cfg['enable_memories'] ?? true),
            isAdmin: SettingsStore::isAdminUser($user),
            netDiag: $netDiag,
        );
    }

    /**
     * Runs a full user question through the LLM + MCP + Plugin Bridge tool loop.
     *
     * @param array<int, array{role: string, content: string}> $history
     * @param array<string, mixed> $pageContext Optional context from current LibreNMS page
     * @param callable|null $onProgress Optional callback: fn(array $event): void
     * @return array{
     *   reply: string,
     *   tools_used: array<int, array<string, mixed>>,
     *   images: array<int, array{tool: string, mimeType: string, data: string}>,
     *   usage: array{prompt_tokens: int, completion_tokens: int},
     *   steps: int
     * }
     */
    public function ask(string $question, array $history = [], array $pageContext = [], ?callable $onProgress = null): array
    {
        $emit = static function (array $event) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($event);
            }
        };

        $emit(['type' => 'status', 'text' => 'Loading LibreNMS tools…']);
        $nativeToolList = $this->nativeTools !== null ? $this->nativeTools->getTools() : [];
        $nativeNameSet = [];
        foreach ($nativeToolList as $nt) {
            if (! empty($nt['name'])) {
                $nativeNameSet[(string) $nt['name']] = true;
            }
        }

        $mcpTools = [];
        if ($this->mcp !== null && $this->dataBackend !== SettingsStore::BACKEND_NATIVE_ONLY) {
            try {
                foreach ($this->mcp->listTools() as $mt) {
                    if (! is_array($mt) || empty($mt['name'])) {
                        continue;
                    }
                    // In native_first mode, native direct tools take precedence over duplicate MCP tool names
                    if ($this->dataBackend === SettingsStore::BACKEND_NATIVE_FIRST && isset($nativeNameSet[(string) $mt['name']])) {
                        continue;
                    }
                    $mcpTools[] = $mt;
                }
            } catch (Throwable $e) {
                // In native_first mode, an unreachable MCP backup is non-fatal
                if ($this->dataBackend === SettingsStore::BACKEND_MCP_ONLY) {
                    throw $e;
                }
            }
        }

        $pluginTools = $this->pluginBridge !== null ? $this->pluginBridge->listTools() : [];
        $selfTools = $this->selfDiagnostics !== null ? $this->selfDiagnostics->listTools() : [];
        $webTools = $this->webSearch !== null ? $this->webSearch->listTools() : [];
        $netDiagTools = $this->netDiag !== null ? $this->netDiag->listTools() : [];
        $sshTools = $this->deviceSsh !== null ? $this->deviceSsh->listTools() : [];
        $manualStore = new ManualLibraryStore();
        $vendorSummary = $manualStore->vendorSummary();
        $manualTools = [];
        if ($vendorSummary !== []) {
            $vendorList = implode(', ', array_map(static fn (array $v): string => $v['vendor'], $vendorSummary));
            $manualTools[] = [
                'name' => 'knowledge_search_manuals',
                'description' => "Hybrid keyword (FTS5/BM25) + semantic search across indexed vendor manuals, release notes, and company standards ({$vendorList}). Filter by OS (e.g. AOS8 vs AOS6), platform (e.g. OS6860N), firmware (e.g. 8.10.x), or knowledge_tier (company_standard, vendor_doc, historical_incident). Returns exact page citations and respects document access controls.",
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Keywords, CLI command, error message, or software version (e.g. "OS6860N ddm optical", "8.10.x BGP", "vlan members untagged")'],
                        'vendor' => ['type' => 'string', 'description' => "Optional vendor filter ({$vendorList})"],
                        'os' => ['type' => 'string', 'description' => 'Exact OS filter to prevent cross-OS syntax errors (e.g. "AOS8", "AOS6", "AOS-CX", "VRP", "IOS-XE")'],
                        'platform' => ['type' => 'string', 'description' => 'Optional hardware platform filter (e.g. "OS6860N", "OS6900")'],
                        'firmware' => ['type' => 'string', 'description' => 'Optional firmware prefix filter (e.g. "8.10")'],
                        'knowledge_tier' => ['type' => 'string', 'enum' => ['company_standard', 'vendor_doc', 'historical_incident'], 'description' => 'Optional trust-tier filter'],
                        'limit' => ['type' => 'integer', 'description' => 'Max excerpts to return (default 6, max 10)'],
                    ],
                    'required' => ['query'],
                ],
            ];
        }

        $memoriesActive = $this->enableMemories && (bool) ($this->userPrefs['enable_memories'] ?? true);
        $memoryTools = [];
        if ($memoriesActive) {
            $memoryTools[] = [
                'name' => 'memory_save',
                'description' => 'Persist an operational fact, naming convention, port role, or preference to AI Memories so it is automatically recalled in all future chats. Use scope="personal" by default, or scope="global" (admin-only) when the user explicitly asks to remember something for the whole team.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'text' => ['type' => 'string', 'description' => 'Concise, clear fact or operational rule to remember (e.g. "Port 1/1/7 on switch0-7 is a telemetry sink")'],
                        'scope' => ['type' => 'string', 'enum' => ['personal', 'global'], 'description' => 'personal (default, private to current user) or global (shared team memory, requires admin)'],
                    ],
                    'required' => ['text'],
                ],
            ];
            $memoryTools[] = [
                'name' => 'memory_list',
                'description' => 'List saved Personal and Global Team AI Memories currently active for this user.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'scope' => ['type' => 'string', 'enum' => ['all', 'personal', 'global'], 'description' => 'Filter by memory scope (default all)'],
                    ],
                ],
            ];
        }

        $skillStore = new SkillLibraryStore();
        $skillTools = [
            [
                'name' => 'skills_list',
                'description' => 'List available NOC Skills (reusable standard operating procedures for AOS8 Virtual Chassis, BGP flapping, 802.1X/NAC, SFP optics, cross-vendor migration, and custom team skills).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => new \stdClass(),
                ],
            ],
            [
                'name' => 'skill_get',
                'description' => 'Fetch the full step-by-step SOP instructions for a specific NOC Skill by its slug ID.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'id' => ['type' => 'string', 'description' => 'Skill slug ID (e.g. "bgp-session-flap-investigation", "failing-sfp-optic-triage")'],
                    ],
                    'required' => ['id'],
                ],
            ],
            [
                'name' => 'discover_tools',
                'description' => 'Dynamically discover and activate additional LibreNMS, plugin bridge, or MCP tools not in the current category subset (e.g. query="oxidized", "semaphore", "bgp", "mtr", "graylog", "nautobot").',
                'inputSchema' => [
                    'type' => 'object',
                    'required' => ['query'],
                    'properties' => [
                        'query' => ['type' => 'string', 'description' => 'Keyword or capability to search across all available tools'],
                    ],
                ],
            ],
        ];
        $extraTools = [];
        $extraToolMap = [];

        foreach ($this->extraMcpClients as $slug => $extClient) {
            try {
                foreach ($extClient->listTools() as $et) {
                    if (! is_array($et) || empty($et['name'])) {
                        continue;
                    }
                    $origName = (string) $et['name'];
                    $prefixed = 'ext_'.$slug.'__'.$origName;
                    $et['name'] = $prefixed;
                    $et['description'] = '['.$slug.' MCP] '.(string) ($et['description'] ?? '');
                    $extraTools[] = $et;
                    $extraToolMap[$prefixed] = ['slug' => $slug, 'orig' => $origName];
                }
            } catch (Throwable) {
                // Non-fatal: skip unreachable external MCP server
            }
        }

        $allTools = WriteActionManager::filterToolsForPolicy(
            array_merge($memoryTools, $skillTools, $netDiagTools, $manualTools, $webTools, $sshTools, $selfTools, $pluginTools, $extraTools, $nativeToolList, $mcpTools),
            $this->canWrite,
            $this->blockDestructive
        );

        $selectedTools = $this->toolFilterMode === SettingsStore::FILTER_ALL
            ? $allTools
            : self::selectToolsForQuery($allTools, $question, $pageContext);

        // Strict allowlist + capability metadata map of tools advertised to the LLM in this session
        $advertisedToolSet = [];
        $advertisedToolMeta = [];
        foreach ($selectedTools as $st) {
            if (! empty($st['name'])) {
                $tName = (string) $st['name'];
                $advertisedToolSet[$tName] = true;
                $advertisedToolMeta[$tName] = $st;
            }
        }

        $knowledgeStore = new KnowledgeStore();
        $learned = $memoriesActive
            ? $knowledgeStore->matchForQuery($this->userId, $question)
            : ['rules' => [], 'patterns' => []];
        $matchedSkills = $skillStore->matchForQuery($question, 2);
        $system = $this->buildSystemPrompt($pageContext, $learned, $vendorSummary, $matchedSkills, $memoriesActive);
        $pendingActions = [];
        $writeMgr = new WriteActionManager();

        // Sanitize prior history (keep last 10 turns max)
        $messages = [];
        $recent = array_slice($history, -10);
        foreach ($recent as $item) {
            $role = ($item['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
            $content = trim((string) ($item['content'] ?? ''));
            if ($content !== '') {
                $messages[] = ['role' => $role, 'content' => $content];
            }
        }
        $messages[] = ['role' => 'user', 'content' => trim($question)];

        $toolsUsed = [];
        $images = [];
        $totalPromptTokens = 0;
        $totalCompletionTokens = 0;
        $steps = 0;
        $finalReply = '';
        $wasTruncated = false;

        // Deterministic Investigation Orchestrator (v2.13.0):
        // Separate PHP calculations/topology/RBAC from LLM reasoning by collecting
        // validated structured evidence before Turn 1 for clear diagnostic intents.
        if ($this->nativeTools !== null) {
            $orchestrationPlan = InvestigationOrchestrator::plan($question, $pageContext, $advertisedToolSet);
            if ($orchestrationPlan !== null) {
                $emit(['type' => 'status', 'text' => 'Collecting structured evidence…']);
                $collected = InvestigationOrchestrator::collect(
                    $orchestrationPlan,
                    $this->nativeTools,
                    $this->maxToolChars,
                    $emit
                );
                foreach ($collected['tools_used'] as $tu) {
                    $toolsUsed[] = $tu;
                }
                if ($collected['evidence_prompt'] !== '') {
                    // Inject sanitized evidence into user-level data context (NEVER into privileged system prompt)
                    $lastIdx = count($messages) - 1;
                    if ($lastIdx >= 0 && ($messages[$lastIdx]['role'] ?? '') === 'user') {
                        $messages[$lastIdx]['content'] .= "\n\n".$collected['evidence_prompt'];
                    } else {
                        $messages[] = ['role' => 'user', 'content' => $collected['evidence_prompt']];
                    }
                }
            }
        }

        for ($step = 1; $step <= $this->maxSteps; $step++) {
            $steps = $step;
            $emit(['type' => 'status', 'text' => $step === 1 ? 'Thinking…' : 'Analyzing results…']);
            $payloadMessages = self::compactMessagesForContext($messages, 90000);
            $response = $this->llm->chat($system, $payloadMessages, $selectedTools);
            $totalPromptTokens += (int) ($response['usage']['prompt_tokens'] ?? 0);
            $totalCompletionTokens += (int) ($response['usage']['completion_tokens'] ?? 0);

            $toolCalls = $response['tool_calls'];
            if ($toolCalls === []) {
                $finalReply = trim($response['content']);
                $wasTruncated = ! empty($response['truncated']);
                break;
            }

            $messages[] = [
                'role' => 'assistant',
                'content' => $response['content'],
                'tool_calls' => $toolCalls,
            ];

            foreach ($toolCalls as $tc) {
                $toolName = $tc['name'];
                $toolArgs = $tc['arguments'];
                $t0 = microtime(true);

                $emit([
                    'type' => 'tool_start',
                    'tool' => $toolName,
                    'text' => self::describeToolActivity($toolName),
                ]);

                try {
                    $toolMeta = $advertisedToolMeta[$toolName] ?? [];
                    $toolCategory = SecurityGuardService::classifyToolCategory($toolName, $toolArgs, $toolMeta);

                    if (! isset($advertisedToolSet[$toolName])) {
                        $result = [
                            'text' => "Blocked: tool '{$toolName}' is not in the advertised toolset for this session.",
                            'images' => [],
                            'isError' => true,
                            'truncated' => false,
                        ];
                    } elseif ($toolCategory === SecurityGuardService::CATEGORY_NETWORK_WRITE || $toolCategory === SecurityGuardService::CATEGORY_EXTERNAL_WRITE) {
                        if ($toolCategory === SecurityGuardService::CATEGORY_NETWORK_WRITE && ! $this->canWrite) {
                            $result = [
                                'text' => "Blocked: '{$toolName}' ({$toolCategory}) is blocked by default in Read-Only mode.",
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                            ];
                        } elseif ($this->blockDestructive && WriteActionManager::isDestructiveTool($toolName, $toolMeta)) {
                            $result = [
                                'text' => "Blocked: '{$toolName}' is a destructive delete/remove action blocked by the Destructive-Delete Guard in AI Settings.",
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                            ];
                        } elseif ($this->requireWriteConfirmation || $toolCategory === SecurityGuardService::CATEGORY_EXTERNAL_WRITE) {
                            $extSlug = isset($extraToolMap[$toolName]) ? $extraToolMap[$toolName]['slug'] : null;
                            $extOrig = isset($extraToolMap[$toolName]) ? $extraToolMap[$toolName]['orig'] : null;
                            $queued = $writeMgr->queue($this->userId, $toolName, $toolArgs, $extSlug, $extOrig, $this->username);
                            $pendingActions[] = $queued;
                            $result = [
                                'text' => "Action ({$toolCategory}) queued for human approval (action_id={$queued['id']}). Do NOT claim it has executed yet; clearly explain the proposed change and ask an authorized user to click Approve in the UI.",
                                'images' => [],
                                'isError' => false,
                                'truncated' => false,
                            ];
                        } else {
                            if (isset($extraToolMap[$toolName])) {
                                $metaExt = $extraToolMap[$toolName];
                                $result = $this->extraMcpClients[$metaExt['slug']]->callTool($metaExt['orig'], $toolArgs, $this->maxToolChars);
                            } elseif ($this->mcp !== null) {
                                $result = $this->mcp->callTool($toolName, $toolArgs, $this->maxToolChars);
                            } else {
                                throw ToolExecutionException::toolUnavailable("Write tool '{$toolName}' requires LibreNMS-MCP.");
                            }
                            WriteActionManager::logAuditEvent($this->username, $toolName, $toolArgs, empty($result['isError']));
                        }
                    } elseif ($toolName === 'memory_save') {
                        if (! $memoriesActive) {
                            $result = [
                                'text' => 'AI Memories are currently disabled in Settings or User Preferences.',
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                            ];
                        } else {
                            $memText = trim((string) ($toolArgs['text'] ?? ''));
                            $reqScope = strtolower(trim((string) ($toolArgs['scope'] ?? 'personal')));
                            if ($memText === '') {
                                $result = [
                                    'text' => 'Error: memory text cannot be empty.',
                                    'images' => [],
                                    'isError' => true,
                                    'truncated' => false,
                                ];
                            } elseif ($reqScope === 'global' && $this->isAdmin && $this->requireWriteConfirmation) {
                                // Require explicit human confirmation before writing to shared Global Team Memories
                                $queued = $writeMgr->queue($this->userId, 'memory_save', ['text' => $memText, 'scope' => 'global'], null, null);
                                $pendingActions[] = $queued;
                                $result = [
                                    'text' => "Global Team Memory save queued for administrator approval (action_id={$queued['id']}). Ask the administrator to click Approve in the UI to commit this shared memory.",
                                    'images' => [],
                                    'isError' => false,
                                    'truncated' => false,
                                ];
                            } else {
                                $effScope = ($reqScope === 'global' && $this->isAdmin) ? 'global' : 'personal';
                                $saved = $knowledgeStore->addRule($memText, $effScope, $this->userId, $this->username, 'ai_auto');
                                $note = ($reqScope === 'global' && ! $this->isAdmin)
                                    ? ' (Saved as Personal Memory because Global Team Memories require administrator privileges.)'
                                    : '';
                                $encoded = json_encode(['saved' => true, 'memory' => $saved, 'note' => trim($note)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                                $result = [
                                    'text' => is_string($encoded) ? $encoded : '{"saved":true}',
                                    'images' => [],
                                    'isError' => false,
                                    'truncated' => false,
                                ];
                            }
                        }
                    } elseif ($toolName === 'memory_list') {
                        if (! $memoriesActive) {
                            $result = [
                                'text' => 'AI Memories are currently disabled.',
                                'images' => [],
                                'isError' => false,
                                'truncated' => false,
                            ];
                        } else {
                            $scopeFilter = strtolower(trim((string) ($toolArgs['scope'] ?? 'all')));
                            $out = [];
                            if ($scopeFilter === 'all' || $scopeFilter === 'global') {
                                $out['global_memories'] = $knowledgeStore->listGlobalRules();
                            }
                            if ($scopeFilter === 'all' || $scopeFilter === 'personal') {
                                $out['personal_memories'] = $knowledgeStore->listUserRules($this->userId);
                            }
                            $encoded = json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            $result = [
                                'text' => is_string($encoded) ? $encoded : '{}',
                                'images' => [],
                                'isError' => false,
                                'truncated' => false,
                            ];
                        }
                    } elseif ($toolName === 'skills_list') {
                        $summary = [];
                        foreach ($skillStore->listAll() as $sk) {
                            if (empty($sk['enabled'])) {
                                continue;
                            }
                            $summary[] = [
                                'id' => $sk['id'],
                                'name' => $sk['name'],
                                'description' => $sk['description'],
                                'triggers' => $sk['triggers'],
                                'built_in' => $sk['built_in'],
                            ];
                        }
                        $encoded = json_encode(['skills' => $summary, 'count' => count($summary)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        $result = [
                            'text' => is_string($encoded) ? $encoded : '[]',
                            'images' => [],
                            'isError' => false,
                            'truncated' => false,
                        ];
                    } elseif ($toolName === 'skill_get') {
                        $sk = $skillStore->get((string) ($toolArgs['id'] ?? ''));
                        if ($sk === null || empty($sk['enabled'])) {
                            $result = [
                                'text' => 'Skill not found or disabled.',
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                            ];
                        } else {
                            $encoded = json_encode($sk, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                            $result = [
                                'text' => is_string($encoded) ? $encoded : '{}',
                                'images' => [],
                                'isError' => false,
                                'truncated' => false,
                            ];
                        }
                    } elseif ($toolName === 'discover_tools') {
                        $dq = strtolower(trim((string) ($toolArgs['query'] ?? '')));
                        $found = [];
                        foreach ($allTools as $cand) {
                            $cn = (string) ($cand['name'] ?? '');
                            if ($cn === '' || $cn === 'discover_tools') {
                                continue;
                            }
                            $hay = strtolower($cn.' '.(string) ($cand['description'] ?? ''));
                            if ($dq === '' || str_contains($hay, $dq)) {
                                if (! isset($advertisedToolSet[$cn])) {
                                    $selectedTools[] = $cand;
                                    $advertisedToolSet[$cn] = true;
                                }
                                $found[] = [
                                    'name' => $cn,
                                    'description' => substr((string) ($cand['description'] ?? ''), 0, 180),
                                ];
                                if (count($found) >= 8) {
                                    break;
                                }
                            }
                        }
                        $encodedFound = json_encode(['activated_tools' => $found, 'count' => count($found)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        $result = [
                            'text' => is_string($encodedFound) ? $encodedFound : '[]',
                            'images' => [],
                            'isError' => false,
                            'truncated' => false,
                        ];
                    } elseif ($toolName === 'knowledge_search_manuals') {
                        $hits = $manualStore->search(
                            query: (string) ($toolArgs['query'] ?? ''),
                            vendor: isset($toolArgs['vendor']) ? (string) $toolArgs['vendor'] : null,
                            limit: (int) ($toolArgs['limit'] ?? 6),
                            filters: [
                                'os' => isset($toolArgs['os']) ? (string) $toolArgs['os'] : '',
                                'platform' => isset($toolArgs['platform']) ? (string) $toolArgs['platform'] : '',
                                'firmware' => isset($toolArgs['firmware']) ? (string) $toolArgs['firmware'] : '',
                                'knowledge_tier' => isset($toolArgs['knowledge_tier']) ? (string) $toolArgs['knowledge_tier'] : '',
                                'is_admin' => $this->isAdmin,
                                'embedding_service' => EmbeddingService::fromSettings(),
                            ],
                        );
                        $encodedHits = json_encode(['matches' => $hits, 'count' => count($hits)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        $result = [
                            'text' => is_string($encodedHits) ? $encodedHits : '[]',
                            'images' => [],
                            'isError' => false,
                            'truncated' => false,
                        ];
                    } elseif ($this->webSearch !== null && WebSearchService::handlesTool($toolName)) {
                        $result = $this->webSearch->callTool($toolName, $toolArgs, $this->maxToolChars);
                    } elseif ($this->netDiag !== null && NetworkDiagService::handlesTool($toolName)) {
                        $result = $this->netDiag->callTool($toolName, $toolArgs, $this->maxToolChars);
                    } elseif ($this->deviceSsh !== null && DeviceSshService::handlesTool($toolName)) {
                        $check = DeviceSshService::validateReadOnlyCommand((string) ($toolArgs['command'] ?? ''));
                        if (! $check['ok']) {
                            $result = [
                                'text' => 'Blocked by Read-Only SSH Guard: '.(string) ($check['reason'] ?? 'Disallowed command.'),
                                'images' => [],
                                'isError' => true,
                                'truncated' => false,
                            ];
                        } elseif ($this->deviceSsh->requiresApproval()) {
                            $queued = $writeMgr->queue($this->userId, $toolName, $toolArgs, null, null);
                            $pendingActions[] = $queued;
                            $result = [
                                'text' => "Read-only SSH command queued for user approval (action_id={$queued['id']}). Do NOT claim it has executed yet; tell the user to click Approve & Execute to run `{$check['command']}`.",
                                'images' => [],
                                'isError' => false,
                                'truncated' => false,
                            ];
                        } else {
                            $quota = SecurityGuardService::checkAndIncrementSshQuota($this->userId, 30);
                            if (! $quota['allowed']) {
                                $result = [
                                    'text' => "Blocked by SSH Command Quota: hourly limit ({$quota['limit']} commands/hour) reached.",
                                    'images' => [],
                                    'isError' => true,
                                    'truncated' => false,
                                ];
                            } else {
                                $result = $this->deviceSsh->runShowCommand($toolArgs, $this->maxToolChars);
                            }
                        }
                    } elseif ($this->selfDiagnostics !== null && SelfDiagnosticsService::handlesTool($toolName)) {
                        $result = $this->selfDiagnostics->callTool($toolName, $toolArgs, $this->maxToolChars);
                    } elseif ($this->pluginBridge !== null && PluginBridgeManager::handlesTool($toolName)) {
                        $result = $this->pluginBridge->callTool($toolName, $toolArgs, $this->maxToolChars);
                    } elseif (isset($extraToolMap[$toolName])) {
                        $metaExt = $extraToolMap[$toolName];
                        $result = $this->extraMcpClients[$metaExt['slug']]->callTool($metaExt['orig'], $toolArgs, $this->maxToolChars);
                    } elseif ($this->nativeTools !== null && NativeLibreNmsToolset::handlesTool($toolName)) {
                        try {
                            $result = $this->nativeTools->callTool($toolName, $toolArgs, $this->maxToolChars);
                        } catch (Throwable $nativeErr) {
                            $isGraph = in_array($toolName, ['device_graph', 'port_graph', 'sensor_graph'], true);
                            $typedErr = ToolExecutionException::classify($nativeErr);
                            // ONLY availability-related failures (TOOL_UNAVAILABLE, TIMEOUT) may fall back to MCP.
                            // Authorization (UNAUTHORIZED, FORBIDDEN), INVALID_ARGUMENTS, NOT_FOUND, and INTERNAL_ERROR MUST terminate.
                            if (! $isGraph && $typedErr->isFallbackEligible() && $this->mcp !== null && $this->dataBackend === SettingsStore::BACKEND_NATIVE_FIRST) {
                                $result = $this->mcp->callTool($toolName, $toolArgs, $this->maxToolChars);
                            } else {
                                throw $typedErr;
                            }
                        }
                    } elseif ($this->mcp !== null) {
                        $result = $this->mcp->callTool($toolName, $toolArgs, $this->maxToolChars);
                    } else {
                        throw new \RuntimeException("Tool '{$toolName}' requires LibreNMS-MCP, which is not configured.");
                    }
                    $durationMs = (int) round((microtime(true) - $t0) * 1000);

                    // Single unified evidence-processing pipeline: secret redaction + normalization + injection guard
                    if (isset($result['text']) && is_string($result['text']) && $result['text'] !== '') {
                        $processed = SecurityGuardService::processEvidenceOutput($toolName, $result['text']);
                        $result['text'] = $processed['sanitized'];
                    }

                    foreach ($result['images'] as $img) {
                        $images[] = [
                            'tool' => $toolName,
                            'mimeType' => $img['mimeType'] ?? 'image/png',
                            'data' => $img['data'] ?? '',
                            'url' => $img['url'] ?? '',
                        ];
                    }

                    $toolsUsed[] = [
                        'name' => $toolName,
                        'arguments' => $toolArgs,
                        'duration_ms' => $durationMs,
                        'is_error' => $result['isError'],
                        'truncated' => $result['truncated'],
                        'preview' => substr($result['text'], 0, 400),
                    ];

                    $emit([
                        'type' => 'tool_done',
                        'tool' => $toolName,
                        'duration_ms' => $durationMs,
                        'is_error' => $result['isError'],
                    ]);

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $tc['id'],
                        'name' => $toolName,
                        'content' => $result['text'],
                    ];
                } catch (Throwable $e) {
                    $durationMs = (int) round((microtime(true) - $t0) * 1000);

                    // Single unified evidence-processing pipeline: secret redaction + normalization + injection guard
                    if (isset($result['text']) && is_string($result['text']) && $result['text'] !== '') {
                        $processed = SecurityGuardService::processEvidenceOutput($toolName, $result['text']);
                        $result['text'] = $processed['sanitized'];
                    }
                    $errText = 'Tool execution error: '.$e->getMessage();

                    $toolsUsed[] = [
                        'name' => $toolName,
                        'arguments' => $toolArgs,
                        'duration_ms' => $durationMs,
                        'is_error' => true,
                        'truncated' => false,
                        'preview' => $errText,
                    ];

                    $emit([
                        'type' => 'tool_done',
                        'tool' => $toolName,
                        'duration_ms' => $durationMs,
                        'is_error' => true,
                    ]);

                    $messages[] = [
                        'role' => 'tool',
                        'tool_call_id' => $tc['id'],
                        'name' => $toolName,
                        'content' => $errText,
                    ];
                }
            }
        }

        // If we hit maxSteps while still calling tools, ask for a final summary without tools
        if ($finalReply === '') {
            $emit(['type' => 'status', 'text' => 'Summarizing findings…']);
            $summaryMessages = self::compactMessagesForContext($messages, 60000);
            $summaryMessages[] = [
                'role' => 'user',
                'content' => 'Stop calling tools. Based on all the tool outputs gathered above, write your complete, structured final answer now.',
            ];
            try {
                $summary = $this->llm->chat($system, $summaryMessages, []);
                $totalPromptTokens += (int) ($summary['usage']['prompt_tokens'] ?? 0);
                $totalCompletionTokens += (int) ($summary['usage']['completion_tokens'] ?? 0);
                $finalReply = trim($summary['content']);
                $wasTruncated = ! empty($summary['truncated']);
            } catch (Throwable) {
                $finalReply = '';
                $wasTruncated = false;
            }
        }

        // Guaranteed fallback: if the provider returned empty content or choked on a large tool-call transcript,
        // synthesize from a clean single-message digest of all collected tool outputs.
        if ($finalReply === '' && $toolsUsed !== []) {
            $emit(['type' => 'status', 'text' => 'Compiling compact diagnostic summary…']);
            $digestPrompt = self::buildCompactToolDigest($question, $toolsUsed, $messages, 24000);
            try {
                $fallback = $this->llm->chat($system, [['role' => 'user', 'content' => $digestPrompt]], []);
                $totalPromptTokens += (int) ($fallback['usage']['prompt_tokens'] ?? 0);
                $totalCompletionTokens += (int) ($fallback['usage']['completion_tokens'] ?? 0);
                $finalReply = trim($fallback['content']);
                $wasTruncated = ! empty($fallback['truncated']);
            } catch (Throwable) {
                $finalReply = '';
                $wasTruncated = false;
            }
        }

        // Seamless auto-continuation when the LLM hits max_tokens mid-table or mid-sentence
        $contAttempts = 0;
        while ($finalReply !== '' && $wasTruncated && $contAttempts < 2) {
            $contAttempts++;
            $emit(['type' => 'status', 'text' => 'Continuing response…']);
            $contMessages = self::compactMessagesForContext($messages, 55000);
            $contMessages[] = ['role' => 'assistant', 'content' => $finalReply];
            $contMessages[] = [
                'role' => 'user',
                'content' => 'Your previous message was cut off at the token limit. Continue seamlessly from the exact character where you stopped without repeating anything.',
            ];
            try {
                $cont = $this->llm->chat($system, $contMessages, []);
                $totalPromptTokens += (int) ($cont['usage']['prompt_tokens'] ?? 0);
                $totalCompletionTokens += (int) ($cont['usage']['completion_tokens'] ?? 0);
                $chunk = (string) ($cont['content'] ?? '');
                if (trim($chunk) === '') {
                    break;
                }
                $finalReply = self::stitchContinuation($finalReply, $chunk);
                $wasTruncated = ! empty($cont['truncated']);
            } catch (Throwable) {
                break;
            }
        }

        $extracted = self::extractFollowups($finalReply, $toolsUsed);
        $cleanReply = SecurityGuardService::validateFinalResponse($extracted['reply']);
        $evidenceLinks = EvidenceFormatter::buildEvidenceLinks($toolsUsed, $pageContext);
        if ($cleanReply !== '' && $evidenceLinks !== [] && ! str_contains($cleanReply, 'Direct Evidence Links:')) {
            $cleanReply .= EvidenceFormatter::renderLinksMarkdown($evidenceLinks);
        }

        $totalToolMs = 0;
        foreach ($toolsUsed as $tu) {
            $totalToolMs += (int) ($tu['duration_ms'] ?? 0);
        }

        return [
            'reply' => $cleanReply !== '' ? $cleanReply : 'I could not generate a response from the configured LLM.',
            'tools_used' => $toolsUsed,
            'evidence_links' => $evidenceLinks,
            'execution_meta' => [
                'fetched_at' => gmdate('c'),
                'total_tool_ms' => $totalToolMs,
                'tool_count' => count($toolsUsed),
            ],
            'images' => $images,
            'followups' => $extracted['followups'],
            'matched_skills' => array_map(static fn (array $s): string => $s['id'], $matchedSkills),
            'suggested_hints' => KnowledgeStore::suggestHintsFromTrace($toolsUsed),
            'pending_actions' => $pendingActions,
            'usage' => [
                'prompt_tokens' => $totalPromptTokens,
                'completion_tokens' => $totalCompletionTokens,
            ],
            'steps' => $steps,
        ];
    }

    public static function describeToolActivity(string $toolName): string
    {
        $n = strtolower($toolName);

        return match (true) {
            $n === 'memory_save' => 'Saving to AI Memories…',
            $n === 'memory_list' => 'Reading AI Memories…',
            $n === 'skills_list' || $n === 'skill_get' => 'Consulting NOC Skills Library…',
            $n === 'discover_tools' => 'Discovering additional relevant tools…',
            $n === 'optical_predictive_analysis' => 'Analyzing optical transceiver degradation & asymmetry…',
            str_starts_with($n, 'change_snapshot_') => 'Running pre/post-change validation engine…',
            str_starts_with($n, 'incident_') => 'Querying persistent AI incident engine…',
            $n === 'correlate_active_alerts' => 'Correlating active alert storm & topology…',
            $n === 'alert_rule_coverage_gap' => 'Auditing alert rule coverage gaps…',
            $n === 'change_impact_correlation' => 'Correlating recent changes & regressions…',
            $n === 'oxidized_fleet_drift' => 'Auditing fleet Oxidized config drift…',
            $n === 'net_ping' => 'Running live ICMP ping from poller…',
            $n === 'net_traceroute' => 'Running live traceroute from poller…',
            $n === 'net_dns_lookup' => 'Resolving DNS record…',
            $n === 'client_locate' => 'Locating endpoint across ARP, FDB & NAC…',
            $n === 'lan_path_trace' => 'Tracing deterministic LAN forwarding path & L2/L3 checks…',
            $n === 'endpoint_diagnose' => 'Running 7-point endpoint connectivity diagnosis…',
            $n === 'port_deep_diagnose' => 'Running 10-category deep port diagnostics…',
            $n === 'aos_vc_diagnose' => 'Diagnosing Alcatel-Lucent AOS Virtual Chassis…',
            $n === 'vlan_consistency_audit' => 'Auditing inter-switch VLAN consistency & OT leaks…',
            $n === 'storm_loop_investigate' => 'Correlating broadcast storm & loop initiating ports…',
            $n === 'web_search' => 'Searching the web…',
            $n === 'device_ssh_show' => 'Running read-only SSH command on device…',
            $n === 'knowledge_search_manuals' => 'Searching vendor manuals & release notes…',
            $n === 'self_poller_health' => 'Inspecting LibreNMS pollers & slow devices…',
            $n === 'self_mysql_diagnostics' => 'Inspecting MySQL queries & table sizes…',
            $n === 'self_update_and_system' => 'Checking LibreNMS updates, logs & disk…',
            $n === 'self_device_poll_profile' => 'Profiling device polling performance…',
            str_contains($n, 'graylog') => 'Searching Graylog logs…',
            str_contains($n, 'nautobot') => 'Querying Nautobot Source of Truth…',
            str_contains($n, 'akvorado') => 'Analyzing Akvorado flow traffic…',
            str_contains($n, 'semaphore') => 'Checking Semaphore Ansible status…',
            str_contains($n, 'mtr') => 'Querying MTR path & latency traces…',
            str_contains($n, 'webssh') => 'Inspecting WebSSH sessions & snippets…',
            str_contains($n, 'oxidized') => 'Reading Oxidized device configuration…',
            str_contains($n, 'alert') => 'Checking LibreNMS alerts…',
            str_contains($n, 'syslog') || str_contains($n, 'eventlog') => 'Inspecting device logs…',
            str_contains($n, 'bgp') || str_contains($n, 'ospf') || str_contains($n, 'vrf') => 'Checking routing state…',
            str_contains($n, 'port') || str_contains($n, 'vlan') || str_contains($n, 'fdb') || str_contains($n, 'arp') => 'Inspecting interfaces & L2/L3 tables…',
            str_contains($n, 'graph') => 'Rendering LibreNMS graph…',
            str_contains($n, 'sensor') || str_contains($n, 'health') => 'Checking hardware sensors…',
            str_contains($n, 'device') => 'Looking up LibreNMS device info…',
            default => 'Running '.$toolName.'…',
        };
    }

    /**
     * Selects core tools + query-relevant tools so both local and cloud LLMs stay fast and accurate.
     *
     * @param array<int, array<string, mixed>> $allTools
     * @param array<string, mixed> $pageContext
     * @return array<int, array<string, mixed>>
     */
    public static function selectToolsForQuery(array $allTools, string $question, array $pageContext = [], int $limit = 28): array
    {
        if (count($allTools) <= $limit) {
            return $allTools;
        }

        $haystack = strtolower($question.' '.json_encode($pageContext));
        $boostTokens = [];

        foreach (self::KEYWORD_GROUPS as $pattern => $tokens) {
            if (preg_match('/('.$pattern.')/i', $haystack) === 1) {
                foreach ($tokens as $tok) {
                    $boostTokens[$tok] = true;
                }
            }
        }

        $scored = [];
        foreach ($allTools as $idx => $tool) {
            $name = strtolower((string) ($tool['name'] ?? ''));
            $score = 0;
            if (
                str_starts_with($name, 'knowledge_')
                || in_array($name, ['web_search', 'device_ssh_show', 'memory_save', 'memory_list', 'skills_list', 'skill_get', 'discover_tools', 'net_ping', 'net_traceroute', 'net_dns_lookup'], true)
            ) {
                $score += 110;
            } elseif (str_starts_with($name, 'plugin_') || str_starts_with($name, 'self_')) {
                $score += 40;
            }
            if (in_array($name, self::CORE_TOOLS, true)) {
                $score += 100;
            }
            foreach (array_keys($boostTokens) as $tok) {
                if (str_contains($name, $tok)) {
                    $score += 150;
                }
            }
            $scored[] = ['score' => $score, 'idx' => $idx, 'tool' => $tool];
        }

        usort($scored, static function (array $a, array $b): int {
            if ($b['score'] !== $a['score']) {
                return $b['score'] <=> $a['score'];
            }

            return $a['idx'] <=> $b['idx'];
        });

        return array_map(
            static fn (array $row): array => $row['tool'],
            array_slice($scored, 0, $limit)
        );
    }

    /**
     * @param array<string, mixed> $pageContext
     * @param array{rules: array<int, string>, patterns: array<int, array<string, mixed>>} $learned
     * @param array<int, array{vendor: string, manuals: int, pages: int}> $vendorSummary
     * @param array<int, array{id: string, name: string, description: string, triggers: array<int, string>, instructions: string, enabled: bool, built_in: bool}> $matchedSkills
     */
    private function buildSystemPrompt(
        array $pageContext,
        array $learned = ['rules' => [], 'patterns' => []],
        array $vendorSummary = [],
        array $matchedSkills = [],
        bool $memoriesActive = true
    ): string {
        $prompt = trim($this->systemPrompt) !== '' ? $this->systemPrompt : SettingsStore::DEFAULT_SYSTEM_PROMPT;
        $prompt .= "\n\n".EvidenceFormatter::buildEvidenceContractPrompt();

        if ($this->personaInstructions !== '') {
            $prompt .= "\n\nActive Agent Persona Instructions:\n".$this->personaInstructions;
        }

        $ctxLines = [];
        if (! empty($pageContext['device_id'])) {
            $ctxLines[] = 'Currently viewed LibreNMS device_id: '.(int) $pageContext['device_id'];
        }
        if (! empty($pageContext['hostname'])) {
            $ctxLines[] = 'Currently viewed hostname: '.(string) $pageContext['hostname'];
        }
        if (! empty($pageContext['alert_id'])) {
            $ctxLines[] = 'Focused alert_id: '.(int) $pageContext['alert_id'];
        }
        if (! empty($pageContext['port_id'])) {
            $ctxLines[] = 'Currently viewed port_id: '.(int) $pageContext['port_id'];
        }
        if (! empty($pageContext['page_path'])) {
            $ctxLines[] = 'Current LibreNMS page path: '.(string) $pageContext['page_path'];
        }

        if ($ctxLines !== []) {
            $prompt .= "\n\nCurrent UI Context (use this when the user says 'this device', 'this port', or 'this alert'):\n- ".implode("\n- ", $ctxLines);
        }

        if ($this->pluginBridge !== null) {
            $disc = $this->pluginBridge->discover();
            $enabledLabels = [];
            foreach ($disc['bridges'] as $b) {
                if ($b['enabled']) {
                    $enabledLabels[] = $b['label'];
                }
            }
            if ($enabledLabels !== []) {
                $prompt .= "\n\nInstalled LibreNMS Plugin Bridges (live read-only tools available): ".implode(', ', $enabledLabels).'. Use these plugin_* tools whenever the user asks about logs, source of truth, flows, or automation.';
            }
        }

        if ($this->knowledgeRules !== '') {
            $prompt .= "\n\nOrganization Network Knowledge & Data Filtering Rules (always apply these):\n".$this->knowledgeRules;
        }

        $style = (string) ($this->userPrefs['response_style'] ?? UserPreferencesStore::STYLE_BALANCED);
        if ($style === UserPreferencesStore::STYLE_CONCISE) {
            $prompt .= "\n\nUser Response Style Preference: Be extra concise, bullet-driven, and NOC-focused. Lead with the answer and key metrics.";
        } elseif ($style === UserPreferencesStore::STYLE_DETAILED) {
            $prompt .= "\n\nUser Response Style Preference: Provide thorough technical explanations, step-by-step reasoning, and concrete CLI diagnostic commands.";
        }

        $personalRules = trim((string) ($this->userPrefs['personal_rules'] ?? ''));
        if ($personalRules !== '') {
            $prompt .= "\n\nUser Personal Notes & Filtering Preferences:\n".$personalRules;
        }

        if (! empty($learned['rules'])) {
            $prompt .= "\n\nSaved AI Memories & Operational Rules (follow these closely):\n- ".implode("\n- ", $learned['rules']);
        }

        if ($memoriesActive) {
            $prompt .= "\n\nAutonomous AI Memories: Whenever the user explicitly asks you to remember a network fact, port role, naming convention, or preference (e.g. 'Remember that...'), immediately call `memory_save` (use `scope=\"global\"` only if the user explicitly asks to remember it for the whole team; otherwise use `scope=\"personal\"`) and confirm what was saved.";
        }

        if ($matchedSkills !== []) {
            $skillBlocks = [];
            foreach ($matchedSkills as $sk) {
                $skillBlocks[] = "### Skill: {$sk['name']} (`{$sk['id']}`)\n{$sk['instructions']}";
            }
            $prompt .= "\n\nActive NOC Skills Library SOPs (automatically matched for this query — follow these structured steps):\n".implode("\n\n", $skillBlocks);
        }
        $prompt .= "\n\nNOC Skills Library: You can also call `skills_list` and `skill_get` at any time to consult additional reusable NOC troubleshooting SOPs.";

        if (! empty($learned['patterns'])) {
            $lines = [];
            foreach ($learned['patterns'] as $pat) {
                $tList = implode(' -> ', (array) ($pat['tools'] ?? []));
                $lines[] = 'Similar query: "'.(string) ($pat['question'] ?? '').'" => Proven tool sequence: ['.$tList.']'.(! empty($pat['note']) ? ' (Note: '.$pat['note'].')' : '');
            }
            if ($lines !== []) {
                $prompt .= "\n\nPreviously Successful Query Patterns (use these tool sequences as guidance when relevant):\n- ".implode("\n- ", $lines);
            }
        }

        if ($vendorSummary !== []) {
            $parts = array_map(
                static fn (array $v): string => sprintf('%s (%d manuals, %d pages)', $v['vendor'], $v['manuals'], $v['pages']),
                $vendorSummary
            );
            $prompt .= "\n\nIndexed Knowledge Library & Trust Hierarchy (use `knowledge_search_manuals` with exact `os`/`platform`/`firmware` filters — ALWAYS cite `filename (p. N)` and NEVER recommend AOS6 commands for AOS8 devices): "
                .implode(', ', $parts)
                .'. Trust precedence: (1) Approved Company Standards (`company_standard`), (2) OS/Firmware-matched Vendor Documentation (`vendor_doc`), (3) Historical Incidents (`historical_incident`), (4) Personal Memories (`personal_memory` — user preferences only, never overriding company standards or security policy).';
        }

        if (! empty($pageContext['attachment_context']) && is_string($pageContext['attachment_context'])) {
            $prompt .= "\n\nUser-Attached Reference Documents / Manuals (cite these when answering):\n".$pageContext['attachment_context'];
        }

        if ($this->canWrite) {
            $prompt .= $this->requireWriteConfirmation
                ? "\n\nAccess Mode: READ-WRITE (Human-in-the-Loop Guarded). When the administrator explicitly asks to perform a write action (e.g. acknowledge an alert, schedule maintenance, update a device/port), you may invoke the corresponding write tool — it will be queued for the administrator to click Approve before executing."
                : "\n\nAccess Mode: READ-WRITE (Direct). You may execute write actions when explicitly requested by the administrator; every write action is logged in LibreNMS Eventlog.";
        }

        $prompt .= "\n\nEvidence-Backed Diagnosis Format: For every troubleshooting or root-cause analysis, clearly distinguish: 1) **Confirmed evidence** (verified facts from tools with exact device/port/metric references), 2) **Missing / unavailable information** (what could not be verified), 3) **Hypotheses / alternative explanations** (never state an unconfirmed hypothesis as fact), and 4) **Recommended actions** (concrete verification steps before replacing hardware).";
        $prompt .= "\n\nVisual Diagrams & RRD Graphs: When asked for a network topology, L2/L3 path trace, or blast-radius/impact map, include a clean fenced ```mermaid block (e.g. `flowchart LR`) using simple alphanumeric node IDs and quoted labels. When asked for traffic, error, CPU, memory, ping, or sensor graphs/charts, call `device_graph`, `port_graph`, or `sensor_graph` — the returned LibreNMS RRD images render inline automatically.";
        $prompt .= "\n\nFollow-Up Suggestions: At the very end of substantive answers, append a single hidden HTML comment `<!--FOLLOWUPS:[\"Short next question 1\",\"Short next question 2\",\"Short next question 3\"]-->` containing 2-3 specific, high-value follow-up questions the engineer can click.";

        return $prompt;
    }

    /**
     * Prevents multi-step tool-calling loops from overflowing LLM context limits
     * by compacting older tool outputs when total message size exceeds $maxTotalChars.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    public static function compactMessagesForContext(array $messages, int $maxTotalChars = 90000): array
    {
        $total = 0;
        foreach ($messages as $m) {
            $total += strlen((string) ($m['content'] ?? ''));
        }
        if ($total <= $maxTotalChars) {
            return $messages;
        }

        $toolIndices = [];
        foreach ($messages as $idx => $m) {
            if (($m['role'] ?? '') === 'tool') {
                $toolIndices[] = $idx;
            }
        }
        if ($toolIndices === []) {
            return $messages;
        }

        $perToolCap = max(600, (int) floor(($maxTotalChars * 0.75) / count($toolIndices)));
        $out = $messages;
        foreach ($toolIndices as $idx) {
            $content = (string) ($out[$idx]['content'] ?? '');
            if (strlen($content) > $perToolCap) {
                $out[$idx]['content'] = substr($content, 0, $perToolCap)."\n...[compacted for context budget]";
            }
        }

        return $out;
    }

    /**
     * Builds a clean, single-turn synthesis prompt from collected tool outputs
     * so the LLM can always produce a final report even after 20+ tool calls.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @param array<int, array<string, mixed>> $messages
     */
    public static function buildCompactToolDigest(string $question, array $toolsUsed, array $messages, int $maxChars = 24000): string
    {
        $toolOutputs = [];
        foreach ($messages as $m) {
            if (($m['role'] ?? '') === 'tool') {
                $toolOutputs[] = [
                    'name' => (string) ($m['name'] ?? 'tool'),
                    'content' => (string) ($m['content'] ?? ''),
                ];
            }
        }

        $count = max(1, count($toolOutputs));
        $perCap = max(400, min(2000, (int) floor(($maxChars - 1500) / $count)));

        $parts = [
            "Original Request:\n".$question,
            "\nCollected Tool Evidence (".count($toolsUsed)." calls — synthesize these into your complete, structured final answer without calling any tools):",
        ];

        $used = 0;
        foreach ($toolOutputs as $idx => $to) {
            $snippet = trim($to['content']);
            if (strlen($snippet) > $perCap) {
                $snippet = substr($snippet, 0, $perCap).'…[truncated]';
            }
            $entry = "\n[".($idx + 1)."] {$to['name']}:\n{$snippet}";
            if ($used + strlen($entry) > $maxChars) {
                break;
            }
            $parts[] = $entry;
            $used += strlen($entry);
        }

        return implode("\n", $parts);
    }

    /**
     * Stitches an auto-continuation chunk onto a truncated reply cleanly
     * (handles both mid-word breaks like `**Ak` + `vorado**` and line breaks).
     */
    public static function stitchContinuation(string $base, string $continuation): string
    {
        $cont = ltrim($continuation, "\r\n");
        if ($cont === '') {
            return $base;
        }
        // If base ends mid-word/mid-token (letter, digit, *, `, |, -), join directly
        $lastChar = substr($base, -1);
        $firstChar = $cont[0];
        if (preg_match('/[A-Za-z0-9*`_-]/', $lastChar) === 1 && preg_match('/[A-Za-z0-9*`_.,;:)\]]/', $firstChar) === 1) {
            return $base.$cont;
        }

        return rtrim($base)."\n".$cont;
    }

    /**
     * Extracts optional `<!--FOLLOWUPS:[...]-->` chips from the LLM reply (stripping
     * the hidden tag cleanly) and provides smart deterministic fallbacks from toolsUsed.
     *
     * @param array<int, array<string, mixed>> $toolsUsed
     * @return array{reply: string, followups: array<int, string>}
     */
    public static function extractFollowups(string $reply, array $toolsUsed = []): array
    {
        $followups = [];
        $clean = $reply;

        if (preg_match('/<!--\s*FOLLOWUPS:\s*(\[[\s\S]*?\])\s*-->/i', $reply, $m) === 1) {
            $parsed = json_decode($m[1], true);
            if (is_array($parsed)) {
                foreach ($parsed as $item) {
                    if (is_string($item)) {
                        $q = trim($item);
                        if ($q !== '' && strlen($q) <= 110) {
                            $followups[] = $q;
                        }
                    }
                    if (count($followups) >= 3) {
                        break;
                    }
                }
            }
            $clean = trim((string) preg_replace('/<!--\s*FOLLOWUPS:\s*\[[\s\S]*?\]\s*-->/i', '', $reply));
        }

        if ($followups === [] && $toolsUsed !== []) {
            $names = array_unique(array_map(static fn (array $t): string => (string) ($t['name'] ?? ''), $toolsUsed));
            if (in_array('device_ports', $names, true) || in_array('port_get', $names, true)) {
                $followups[] = 'Plot 24h traffic & error RRD graphs for the degraded port';
            }
            if (in_array('device_get', $names, true) && ! in_array('oxidized_config_get', $names, true)) {
                $followups[] = 'Fetch Oxidized running config and audit settings';
            }
            if (in_array('alerts_get', $names, true)) {
                $followups[] = 'Build a chronological T-minus incident timeline';
            }
            if (in_array('device_get', $names, true) && ! in_array('links_list', $names, true)) {
                $followups[] = 'Draw an LLDP topology & blast-radius diagram';
            }
            $followups = array_slice($followups, 0, 3);
        }

        return ['reply' => $clean, 'followups' => $followups];
    }
}
