@extends('layouts.librenmsv1')

@section('title', 'LibreNMS AI — Settings')

@section('content')
<div class="container-fluid" style="padding: 15px 20px 40px; max-width: 980px;">
    <div class="row" style="margin-bottom: 14px;">
        <div class="col-md-8">
            <h3 style="margin: 0;"><i class="fa fa-cog"></i> LibreNMS AI — Settings</h3>
        </div>
        <div class="col-md-4 text-right">
            <a href="{{ route('ai_plugin.index') }}" class="btn btn-default btn-sm">
                <i class="fa fa-arrow-left"></i> Back to LibreNMS AI
            </a>
        </div>
    </div>

    @if(session('ai_success'))
        <div class="alert alert-success">{{ session('ai_success') }}</div>
    @endif
    @if(session('ai_error'))
        <div class="alert alert-danger">{{ session('ai_error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger">
            <ul style="margin: 0; padding-left: 18px;">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <ul class="nav nav-tabs" id="ai-settings-tabs" style="margin-bottom: 16px;">
        <li class="active"><a href="#connections" data-ai-tab="connections"><i class="fa fa-plug"></i> Connections &amp; LLM</a></li>
        <li><a href="#behavior" data-ai-tab="behavior"><i class="fa fa-sliders"></i> Agent &amp; Security</a></li>
        <li><a href="#models" data-ai-tab="models"><i class="fa fa-cubes"></i> Models &amp; Runbooks</a></li>
        <li><a href="#digest" data-ai-tab="digest"><i class="fa fa-bell-o"></i> Proactive Digest</a></li>
        <li><a href="#usage" data-ai-tab="usage"><i class="fa fa-bar-chart"></i> Usage &amp; Knowledge
            @if(count($globalLearnedRules ?? []) > 0)
                <span class="badge">{{ count($globalLearnedRules) }}</span>
            @endif
        </a></li>
        <li><a href="#manuals" data-ai-tab="manuals"><i class="fa fa-book"></i> Vendor Manuals
            @if(count($indexedManuals ?? []) > 0)
                <span class="badge">{{ count($indexedManuals) }}</span>
            @endif
        </a></li>
    </ul>

    <form method="POST" action="{{ route('ai_plugin.settings.save') }}" id="ai-settings-form">
        @csrf

        <div class="ai-tab-pane" data-tab="connections">
        {{-- 1. LibreNMS Data Backend & Optional MCP Backup --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>1. LibreNMS Data Backend &amp; MCP Connector (Backup / Optional)</strong>
            </div>
            <div class="panel-body">
                <div class="form-group">
                    <label for="data_backend">Data Access Mode</label>
                    @php $dbMode = old('data_backend', $settings['data_backend'] ?? 'native_first'); @endphp
                    <select class="form-control" id="data_backend" name="data_backend">
                        <option value="native_first" {{ $dbMode === 'native_first' ? 'selected' : '' }}>
                            Native Direct + MCP Backup (Recommended — 23 core LibreNMS &amp; Oxidized tools run directly in PHP; MCP handles fallback &amp; extra tools)
                        </option>
                        <option value="native_only" {{ $dbMode === 'native_only' ? 'selected' : '' }}>
                            Native Direct Only (100% standalone inside LibreNMS — no external MCP server needed)
                        </option>
                        <option value="mcp_only" {{ $dbMode === 'mcp_only' ? 'selected' : '' }}>
                            MCP Primary (route all core LibreNMS &amp; Oxidized queries through librenms-mcp)
                        </option>
                    </select>
                    <p class="help-block">
                        <strong>Native Direct</strong> queries LibreNMS's database and Oxidized directly inside PHP (~5ms, RBAC-scoped, zero extra hops). Leaving your <code>librenms-mcp</code> URL configured below keeps it ready as an automatic backup and provides specialized tools (graphs, billing, write actions).
                    </p>
                </div>

                <div class="row">
                    <div class="col-md-8">
                        <div class="form-group">
                            <label for="mcp_url">MCP Endpoint URL <small class="text-muted">(optional in Native Direct modes)</small></label>
                            <input type="url" class="form-control" id="mcp_url" name="mcp_url"
                                   placeholder="http://192.168.4.146:8220/mcp"
                                   value="{{ old('mcp_url', $settings['mcp_url']) }}">
                            <p class="help-block">Streamable HTTP endpoint of your <code>mhajder/librenms-mcp</code> container (usually ends with <code>/mcp</code>).</p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="mcp_timeout">MCP Timeout (seconds)</label>
                            <input type="number" class="form-control" id="mcp_timeout" name="mcp_timeout"
                                   min="5" max="120" value="{{ old('mcp_timeout', $settings['mcp_timeout']) }}">
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label for="mcp_bearer_token">MCP Bearer Token (encrypted at rest)</label>
                    <input type="password" class="form-control" id="mcp_bearer_token" name="mcp_bearer_token"
                           placeholder="{{ $settings['has_db_mcp_token'] ? '•••••••• (saved in DB — leave blank to keep)' : 'Paste MCP_HTTP_BEARER_TOKEN' }}"
                           autocomplete="new-password">
                    @if($settings['has_db_mcp_token'])
                        <label style="font-weight:normal; margin-top:4px;">
                            <input type="checkbox" name="clear_mcp_token" value="1"> Clear saved MCP token
                        </label>
                    @endif
                </div>

                <div class="checkbox">
                    <label>
                        <input type="checkbox" id="mcp_verify_ssl" name="mcp_verify_ssl" value="1"
                               @checked(old('mcp_verify_ssl', $settings['mcp_verify_ssl']))>
                        Verify SSL certificate for MCP URL
                    </label>
                </div>

                <div style="margin-top: 10px; display:flex; align-items:center; gap:10px;">
                    <button type="button" id="btn-test-mcp" class="btn btn-info btn-sm">
                        <i class="fa fa-plug"></i> Test MCP Connection
                    </button>
                    <span id="mcp-test-result" style="font-size: 12px;"></span>
                </div>
            </div>
        </div>

        {{-- 2. LLM Provider Settings --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>2. LLM Provider (Bring Your Own Model)</strong>
            </div>
            <div class="panel-body">
                <div class="form-group">
                    <label>Quick Presets</label>
                    <div style="display:flex; flex-wrap:wrap; gap:6px;">
                        <button type="button" class="btn btn-default btn-xs llm-preset" data-provider="openai_compatible" data-url="https://api.openai.com/v1" data-model="gpt-4o-mini">OpenAI</button>
                        <button type="button" class="btn btn-default btn-xs llm-preset" data-provider="openai_compatible" data-url="http://127.0.0.1:11434/v1" data-model="qwen2.5:14b">Ollama (Local)</button>
                        <button type="button" class="btn btn-default btn-xs llm-preset" data-provider="anthropic" data-url="https://api.anthropic.com" data-model="claude-sonnet-4-20250514">Anthropic Claude</button>
                        <button type="button" class="btn btn-default btn-xs llm-preset" data-provider="gemini" data-url="https://generativelanguage.googleapis.com/v1beta" data-model="gemini-2.5-flash">Google Gemini</button>
                        <button type="button" class="btn btn-default btn-xs llm-preset" data-provider="openai_compatible" data-url="https://openrouter.ai/api/v1" data-model="anthropic/claude-sonnet-4">OpenRouter</button>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="llm_provider">Provider Protocol</label>
                            <select class="form-control" id="llm_provider" name="llm_provider">
                                <option value="openai_compatible" @selected(old('llm_provider', $settings['llm_provider']) === 'openai_compatible')>OpenAI-Compatible (OpenAI, Ollama, vLLM, OpenRouter)</option>
                                <option value="anthropic" @selected(old('llm_provider', $settings['llm_provider']) === 'anthropic')>Anthropic (Claude Messages API)</option>
                                <option value="gemini" @selected(old('llm_provider', $settings['llm_provider']) === 'gemini')>Google Gemini (Native API)</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-8">
                        <div class="form-group">
                            <label for="llm_base_url">Base URL</label>
                            <input type="url" class="form-control" id="llm_base_url" name="llm_base_url"
                                   value="{{ old('llm_base_url', $settings['llm_base_url']) }}" required>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="llm_api_key">API Key (encrypted at rest; optional for local Ollama)</label>
                            <input type="password" class="form-control" id="llm_api_key" name="llm_api_key"
                                   placeholder="{{ $settings['has_db_llm_key'] ? '•••••••• (saved in DB — leave blank to keep)' : 'sk-... / API key' }}"
                                   autocomplete="new-password">
                            @if($settings['has_db_llm_key'])
                                <label style="font-weight:normal; margin-top:4px;">
                                    <input type="checkbox" name="clear_llm_key" value="1"> Clear saved API key
                                </label>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="llm_model">Model ID</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="llm_model" name="llm_model"
                                       list="llm-models-datalist"
                                       value="{{ old('llm_model', $settings['llm_model']) }}" required>
                                <span class="input-group-btn">
                                    <button type="button" id="btn-fetch-models" class="btn btn-default" title="Fetch models from provider">
                                        <i class="fa fa-list"></i> Fetch
                                    </button>
                                </span>
                            </div>
                            <datalist id="llm-models-datalist"></datalist>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="llm_temperature">Temperature (0.0–1.0)</label>
                            <input type="number" step="0.05" class="form-control" id="llm_temperature" name="llm_temperature"
                                   min="0" max="1" value="{{ old('llm_temperature', $settings['llm_temperature'] ?? 0.2) }}">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="llm_max_tokens">Max Output Tokens</label>
                            <input type="number" class="form-control" id="llm_max_tokens" name="llm_max_tokens"
                                   min="512" max="32768" value="{{ old('llm_max_tokens', $settings['llm_max_tokens'] ?? 4096) }}">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="llm_timeout">LLM Timeout (seconds)</label>
                            <input type="number" class="form-control" id="llm_timeout" name="llm_timeout"
                                   min="10" max="300" value="{{ old('llm_timeout', $settings['llm_timeout']) }}">
                        </div>
                    </div>
                    <div class="col-md-3" style="padding-top: 26px;">
                        <label style="font-weight: normal;">
                            <input type="checkbox" id="llm_verify_ssl" name="llm_verify_ssl" value="1"
                                   @checked(old('llm_verify_ssl', $settings['llm_verify_ssl']))>
                            Verify SSL
                        </label>
                    </div>
                </div>

                <div style="margin-top: 6px; display:flex; align-items:center; gap:10px;">
                    <button type="button" id="btn-test-llm" class="btn btn-info btn-sm">
                        <i class="fa fa-comment"></i> Test LLM Connection
                    </button>
                    <span id="llm-test-result" style="font-size: 12px;"></span>
                </div>
            </div>
        </div>
        </div>

        <div class="ai-tab-pane" data-tab="behavior" style="display:none;">
        {{-- 3. Agent & UI Behavior --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>3. Agent &amp; UI Behavior</strong>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="max_tool_steps">Max MCP Tool Steps per Question</label>
                            <input type="number" class="form-control" id="max_tool_steps" name="max_tool_steps"
                                   min="1" max="15" value="{{ old('max_tool_steps', $settings['max_tool_steps']) }}">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="max_tool_chars">Max Characters per Tool Output</label>
                            <input type="number" class="form-control" id="max_tool_chars" name="max_tool_chars"
                                   min="2000" max="40000" value="{{ old('max_tool_chars', $settings['max_tool_chars']) }}">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="tool_filter_mode">MCP Tool Selection</label>
                            <select class="form-control" id="tool_filter_mode" name="tool_filter_mode">
                                <option value="smart" @selected(old('tool_filter_mode', $settings['tool_filter_mode']) === 'smart')>Smart Filter (core + query-relevant ~36 tools)</option>
                                <option value="all" @selected(old('tool_filter_mode', $settings['tool_filter_mode']) === 'all')>Expose All MCP Tools (77+ tools)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="checkbox">
                    <label>
                        <input type="checkbox" name="enable_plugin_bridges" value="1"
                               @checked(old('enable_plugin_bridges', $settings['enable_plugin_bridges'] ?? true))>
                        <strong>Auto-discover &amp; query installed LibreNMS plugins (read-only)</strong> — lets AI read Graylog, Nautobot, Akvorado Flow, Semaphore, MTR, WebSSH, and any future plugin implementing <code>Services\AiToolBridge</code>.
                    </label>
                </div>

                @if(!empty($pluginDiscovery['bridges']))
                    <div style="margin: 10px 0 14px; padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; font-size: 12px;">
                        <div style="font-weight: 700; margin-bottom: 6px;">Discovered Plugin Bridges (toggle individually):</div>
                        @foreach($pluginDiscovery['bridges'] as $slug => $bridge)
                            <div style="display:flex; align-items:center; justify-content:space-between; padding: 4px 0; border-bottom: 1px solid rgba(128,128,128,0.12);">
                                <label style="margin:0; font-weight:normal; cursor:pointer;">
                                    <input type="checkbox" name="enabled_bridges[{{ $slug }}]" value="1"
                                           @checked(!empty($settings['enabled_bridges'][$slug] ?? true))>
                                    <strong>{{ $bridge['label'] }}</strong>
                                    <span class="text-muted"> — {{ $bridge['description'] }}</span>
                                </label>
                                @if($bridge['enabled'])
                                    <span class="label label-success">Connected ({{ count($bridge['tools']) }} tools)</span>
                                @else
                                    <span class="label label-default">Not installed / disabled</span>
                                @endif
                            </div>
                        @endforeach
                        @if(! empty($pluginDiscovery['other_active_plugins']))
                            <div style="margin-top:8px;padding-top:6px;border-top:1px dashed rgba(128,128,128,0.25);font-size:11px;">
                                <strong>Other Active LibreNMS Plugins Detected:</strong>
                                @foreach($pluginDiscovery['other_active_plugins'] as $op)
                                    <span class="label label-default" style="margin-left:4px;">{{ $op }}</span>
                                @endforeach
                                <span class="text-muted" style="margin-left:6px;">(Implement <code>Services\AiToolBridge</code> in a plugin to auto-expose custom AI tools.)</span>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="row">
                    <div class="col-md-6">
                        <div class="checkbox">
                            <label><input type="checkbox" name="device_tab" value="1" @checked(old('device_tab', $settings['device_tab'] ?? true))> Show native <strong>AI</strong> tab on every Device page</label>
                        </div>
                        <div class="checkbox">
                            <label><input type="checkbox" name="navbar_button" value="1" @checked(old('navbar_button', $settings['navbar_button']))> Show top-bar <strong>AI</strong> icon &amp; slide-over drawer next to <strong>Alerts</strong></label>
                        </div>
                        <div class="checkbox">
                            <label><input type="checkbox" name="enable_streaming" value="1" @checked(old('enable_streaming', $settings['enable_streaming'] ?? true))> Enable live SSE step-by-step progress streaming</label>
                        </div>
                        <div class="checkbox">
                            <label><input type="checkbox" name="enable_self_diagnostics" value="1" @checked(old('enable_self_diagnostics', $settings['enable_self_diagnostics'] ?? true))> Enable <strong>LibreNMS Self-Diagnostics</strong> (Admin-only: pollers, slow devices, MySQL, updates)</label>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="checkbox">
                            <label><input type="checkbox" name="enable_clickable_links" value="1" @checked(old('enable_clickable_links', $settings['enable_clickable_links'] ?? true))> Auto-link hostnames &amp; <code>device_id</code> to LibreNMS Device pages</label>
                        </div>
                        <div class="checkbox">
                            <label><input type="checkbox" name="enable_export" value="1" @checked(old('enable_export', $settings['enable_export'] ?? true))> Enable Copy Answer, PDF/Markdown Export &amp; Findings Report</label>
                        </div>
                        <div class="checkbox">
                            <label><input type="checkbox" name="enable_slash_runbooks" value="1" @checked(old('enable_slash_runbooks', $settings['enable_slash_runbooks'] ?? true))> Enable <code>/</code> Slash-Command NOC Runbooks</label>
                        </div>
                    </div>
                </div>

                <hr style="margin: 12px 0;">

                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="access_mode">Access Mode</label>
                            <select class="form-control" id="access_mode" name="access_mode">
                                <option value="read_only" @selected(old('access_mode', $settings['access_mode'] ?? 'read_only') === 'read_only')>Read-Only (default — blocks all write tools)</option>
                                <option value="read_write" @selected(old('access_mode', $settings['access_mode'] ?? 'read_only') === 'read_write')>Read-Write (Admin-only opt-in; requires MCP READ_ONLY_MODE=false)</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-4" style="padding-top: 22px;">
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="require_write_confirmation" value="1" @checked(old('require_write_confirmation', $settings['require_write_confirmation'] ?? true))>
                            Require <strong>Approve</strong> card before write actions
                        </label>
                    </div>
                    <div class="col-md-4" style="padding-top: 22px;">
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="block_destructive_deletes" value="1" @checked(old('block_destructive_deletes', $settings['block_destructive_deletes'] ?? true))>
                            Block destructive delete/remove tools
                        </label>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="allowed_access">Who Can Use LibreNMS AI</label>
                            <select class="form-control" id="allowed_access" name="allowed_access">
                                <option value="all" @selected(old('allowed_access', $settings['allowed_access'] ?? 'all') === 'all')>All logged-in LibreNMS users</option>
                                <option value="global_read" @selected(old('allowed_access', $settings['allowed_access'] ?? 'all') === 'global_read')>Admins &amp; Global-Read users only</option>
                                <option value="admin" @selected(old('allowed_access', $settings['allowed_access'] ?? 'all') === 'admin')>Administrators only</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="history_max_conversations">Max Saved Chats per User</label>
                            <input type="number" class="form-control" id="history_max_conversations" name="history_max_conversations"
                                   min="5" max="100" value="{{ old('history_max_conversations', $settings['history_max_conversations'] ?? 30) }}">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="history_retention_days">Auto-Prune Unpinned Chats (days, 0 = never)</label>
                            <input type="number" class="form-control" id="history_retention_days" name="history_retention_days"
                                   min="0" max="365" value="{{ old('history_retention_days', $settings['history_retention_days'] ?? 0) }}">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="daily_token_limit">Daily Token Budget per Non-Admin User <small class="text-muted">(0 = unlimited)</small></label>
                            <input type="number" class="form-control input-sm" id="daily_token_limit" name="daily_token_limit"
                                   min="0" max="50000000" step="10000" value="{{ old('daily_token_limit', $settings['daily_token_limit'] ?? 0) }}">
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="daily_request_limit">Daily Request Limit per Non-Admin User <small class="text-muted">(0 = unlimited)</small></label>
                            <input type="number" class="form-control input-sm" id="daily_request_limit" name="daily_request_limit"
                                   min="0" max="10000" value="{{ old('daily_request_limit', $settings['daily_request_limit'] ?? 0) }}">
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="checkbox" style="margin-top: 6px;">
                            <label><input type="checkbox" name="enable_history" value="1" @checked(old('enable_history', $settings['enable_history'] ?? true))> Enable private per-user Chat History</label>
                        </div>
                        <div class="checkbox" style="margin-top: 6px;">
                            <label><input type="checkbox" name="enable_memories" value="1" @checked(old('enable_memories', $settings['enable_memories'] ?? true))> Enable Autonomous AI Memories (<code>memory_save</code> / <code>memory_list</code> &amp; recall)</label>
                        </div>
                        <div class="checkbox" style="margin-top: 6px;">
                            <label><input type="checkbox" name="enable_net_diag" value="1" @checked(old('enable_net_diag', $settings['enable_net_diag'] ?? false))> Enable Live Reachability Tools (<code>net_ping</code>, <code>net_traceroute</code>, <code>net_dns_lookup</code>)</label>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="form-group">
                            <label for="report_header_title">PDF / Markdown Report Title</label>
                            <input type="text" class="form-control input-sm" id="report_header_title" name="report_header_title"
                                   value="{{ old('report_header_title', $settings['report_header_title'] ?? 'LibreNMS AI — Investigation Report') }}">
                        </div>
                    </div>
                    <div class="col-md-3" style="padding-top: 24px;">
                        <label style="font-weight:normal;">
                            <input type="checkbox" name="report_include_tools" value="1" @checked(old('report_include_tools', $settings['report_include_tools'] ?? true))>
                            Include tools in reports
                        </label>
                    </div>
                </div>

                <div class="form-group" style="margin-top: 8px;">
                    <label for="knowledge_rules">Organization Network Knowledge &amp; Data Filtering Rules</label>
                    <textarea class="form-control" id="knowledge_rules" name="knowledge_rules" rows="4"
                              placeholder="Examples:&#10;- Alcatel switches at Berlin log to Graylog only (skip LibreNMS syslog).&#10;- Ignore port-down alerts on access ports unless description contains UPLINK.&#10;- Always include Oxidized last-backup status when auditing core routers.">{{ old('knowledge_rules', $settings['knowledge_rules'] ?? '') }}</textarea>
                    <p class="help-block">Automatically injected into every AI query so the AI filters noise and follows your NOC's exact conventions.</p>
                </div>

                <div class="form-group" style="margin-top: 10px;">
                    <label for="system_prompt">Base System Prompt</label>
                    <textarea class="form-control" id="system_prompt" name="system_prompt" rows="5">{{ old('system_prompt', $settings['system_prompt']) }}</textarea>
                </div>
            </div>
        </div>

        {{-- 3b. Web Search & Outbound Proxy --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong><i class="fa fa-globe"></i> Web Search &amp; Outbound HTTP/SOCKS Proxy (Opt-in)</strong>
            </div>
            <div class="panel-body">
                <div class="checkbox" style="margin-top:0;">
                    <label>
                        <input type="checkbox" name="enable_web_search" value="1" @checked(old('enable_web_search', $settings['enable_web_search'] ?? false))>
                        <strong>Enable built-in <code>web_search</code> tool</strong> (look up CVEs, firmware advisories, SNMP OIDs &amp; vendor KB articles)
                    </label>
                </div>
                <div class="row" style="margin-top:10px;">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="web_search_provider">Search Provider</label>
                            @php $wsProv = old('web_search_provider', $settings['web_search_provider'] ?? 'duckduckgo'); @endphp
                            <select class="form-control input-sm" id="web_search_provider" name="web_search_provider">
                                <option value="duckduckgo" {{ $wsProv === 'duckduckgo' ? 'selected' : '' }}>DuckDuckGo (No API key needed)</option>
                                <option value="searxng" {{ $wsProv === 'searxng' ? 'selected' : '' }}>Self-Hosted SearXNG</option>
                                <option value="brave" {{ $wsProv === 'brave' ? 'selected' : '' }}>Brave Search API</option>
                                <option value="tavily" {{ $wsProv === 'tavily' ? 'selected' : '' }}>Tavily Search API</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="web_search_searxng_url">SearXNG URL <small class="text-muted">(if SearXNG)</small></label>
                            <input type="url" class="form-control input-sm" id="web_search_searxng_url" name="web_search_searxng_url"
                                   value="{{ old('web_search_searxng_url', $settings['web_search_searxng_url'] ?? '') }}"
                                   placeholder="http://192.168.4.146:8080">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="web_search_api_key">Search API Key <small class="text-muted">(Brave / Tavily)</small></label>
                            <input type="password" class="form-control input-sm" id="web_search_api_key" name="web_search_api_key"
                                   placeholder="{{ !empty($settings['has_db_web_search_key']) ? '•••••••• (saved — leave blank to keep)' : 'Optional API key' }}"
                                   autocomplete="new-password">
                            @if(!empty($settings['has_db_web_search_key']))
                                <label style="font-weight:normal;margin-top:3px;font-size:11px;">
                                    <input type="checkbox" name="clear_web_search_key" value="1"> Clear saved search API key
                                </label>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-8">
                        <div class="form-group" style="margin-bottom:4px;">
                            <label for="web_proxy_url">Outbound HTTP / HTTPS / SOCKS5 Proxy URL <small class="text-muted">(optional, encrypted at rest)</small></label>
                            <input type="text" class="form-control input-sm" id="web_proxy_url" name="web_proxy_url"
                                   value="{{ old('web_proxy_url', $settings['web_proxy_url'] ?? '') }}"
                                   placeholder="http://proxy.corp:3128  or  http://user:pass@proxy.corp:3128  or  socks5h://127.0.0.1:1080">
                        </div>
                    </div>
                    <div class="col-md-4" style="padding-top:24px;">
                        <label style="font-weight:normal;font-size:12px;">
                            <input type="checkbox" name="web_proxy_for_llm" value="1" @checked(old('web_proxy_for_llm', $settings['web_proxy_for_llm'] ?? false))>
                            Also route LLM API calls through this proxy
                        </label>
                    </div>
                </div>
                <div style="margin-top:8px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <button type="button" id="btn-test-web-search" class="btn btn-info btn-xs">
                        <i class="fa fa-search"></i> Test Web Search
                    </button>
                    <span id="web-search-test-result" style="font-size:12px;"></span>
                </div>
            </div>
        </div>

        {{-- 3c. Read-Only Live SSH CLI Runner --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong><i class="fa fa-terminal"></i> Read-Only Live SSH CLI Runner (<code>device_ssh_show</code> — Opt-in)</strong>
            </div>
            <div class="panel-body">
                <div class="checkbox" style="margin-top:0;">
                    <label>
                        <input type="checkbox" name="enable_ssh_runner" value="1" @checked(old('enable_ssh_runner', $settings['enable_ssh_runner'] ?? false))>
                        <strong>Enable Read-Only Live SSH CLI Runner</strong> (powered by LibreNMS's bundled <code>phpseclib</code>)
                    </label>
                </div>
                <p class="help-block" style="margin-top:4px;">
                    Strictly PHP-enforced allowlist: permits <strong>only</strong> read-only inspection commands (<code>show ...</code>, <code>display ...</code>, <code>get ...</code>, <code>ping</code>, <code>traceroute</code>, MikroTik <code>... print</code>). Hard-blocks chaining (<code>; &amp;&amp; || |</code>) and all config/write/reboot commands. Every command respects per-user device RBAC and is audited in LibreNMS <strong>Eventlog</strong>. Use a dedicated read-only TACACS+/RADIUS/local account.
                </p>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="ssh_username">Read-Only SSH Username</label>
                            <input type="text" class="form-control input-sm" id="ssh_username" name="ssh_username"
                                   value="{{ old('ssh_username', $settings['ssh_username'] ?? '') }}"
                                   placeholder="librenms-ro" autocomplete="off">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="ssh_password" style="white-space:nowrap;">SSH Password <small class="text-muted">(encrypted)</small></label>
                            <input type="password" class="form-control input-sm" id="ssh_password" name="ssh_password"
                                   placeholder="{{ !empty($settings['has_db_ssh_password']) ? '•••••••• (saved — leave blank to keep)' : 'Password or key passphrase' }}"
                                   autocomplete="new-password">
                            @if(!empty($settings['has_db_ssh_password']))
                                <label style="font-weight:normal;margin-top:3px;font-size:11px;">
                                    <input type="checkbox" name="clear_ssh_password" value="1"> Clear saved SSH password
                                </label>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group">
                            <label for="ssh_port">SSH Port</label>
                            <input type="number" class="form-control input-sm" id="ssh_port" name="ssh_port"
                                   min="1" max="65535" value="{{ old('ssh_port', $settings['ssh_port'] ?? 22) }}">
                        </div>
                    </div>
                    <div class="col-md-2">
                        <div class="form-group">
                            <label for="ssh_timeout">Timeout (s)</label>
                            <input type="number" class="form-control input-sm" id="ssh_timeout" name="ssh_timeout"
                                   min="5" max="60" value="{{ old('ssh_timeout', $settings['ssh_timeout'] ?? 15) }}">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="ssh_approval_mode">Execution Approval Mode</label>
                            @php $sshApp = old('ssh_approval_mode', $settings['ssh_approval_mode'] ?? 'require_approval'); @endphp
                            <select class="form-control input-sm" id="ssh_approval_mode" name="ssh_approval_mode">
                                <option value="require_approval" {{ $sshApp === 'require_approval' ? 'selected' : '' }}>
                                    Require Approve Click (Recommended)
                                </option>
                                <option value="auto_run" {{ $sshApp === 'auto_run' ? 'selected' : '' }}>
                                    Auto-Run Safe Read-Only Commands
                                </option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="ssh_private_key">SSH Private Key <small class="text-muted">(optional PEM/OpenSSH, encrypted at rest)</small></label>
                            <textarea class="form-control input-sm" id="ssh_private_key" name="ssh_private_key" rows="2"
                                      placeholder="{{ !empty($settings['has_db_ssh_key']) ? '•••••••• (private key saved in DB — leave blank to keep)' : '-----BEGIN OPENSSH PRIVATE KEY-----' }}"></textarea>
                            @if(!empty($settings['has_db_ssh_key']))
                                <label style="font-weight:normal;margin-top:3px;font-size:11px;">
                                    <input type="checkbox" name="clear_ssh_key" value="1"> Clear saved SSH private key
                                </label>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
        </div>

        <div class="ai-tab-pane" data-tab="models" style="display:none;">
        {{-- 4. Additional Model Profiles (In-Chat Model Switcher) --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                <strong>4. Additional Model Profiles (In-Chat Model Switcher)</strong>
                <button type="button" id="btn-add-profile" class="btn btn-default btn-xs"><i class="fa fa-plus"></i> Add Model Profile</button>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">Optional: add extra models (e.g. a fast local Ollama model alongside Claude/GPT/Gemini) to switch between them right from the chat bar. Leave Provider / Base URL / API Key blank to reuse your primary LLM settings.</p>
                <div id="profiles-container" style="display:flex;flex-direction:column;gap:8px;"></div>
                <input type="hidden" name="model_profiles_json" id="model_profiles_json" value="[]">
            </div>
        </div>

        {{-- 5. Additional External MCP Servers --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                <strong>5. Additional External MCP Servers (Streamable HTTP)</strong>
                <button type="button" id="btn-add-mcp" class="btn btn-default btn-xs"><i class="fa fa-plus"></i> Add MCP Server</button>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">Optional: connect extra Streamable HTTP MCP servers (e.g. Proxmox, vCenter, Cloudflare, Jira/GLPI) alongside <code>librenms-mcp</code> and your auto-discovered LibreNMS plugins. Tokens are encrypted at rest.</p>
                <div id="extra-mcp-container" style="display:flex;flex-direction:column;gap:8px;"></div>
                <input type="hidden" name="extra_mcp_servers_json" id="extra_mcp_servers_json" value="[]">
            </div>
        </div>

        {{-- 6. Custom Slash-Command Runbooks --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                <strong>6. Custom Slash-Command NOC Runbooks</strong>
                <button type="button" id="btn-add-runbook" class="btn btn-default btn-xs"><i class="fa fa-plus"></i> Add Runbook</button>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">Built-in commands: <code>/digest</code>, <code>/health</code>, <code>/morning</code>, <code>/handover</code>, <code>/correlate</code>, <code>/audit</code>, <code>/trace</code>, <code>/timeline</code>, <code>/capacity</code>, <code>/postmortem</code>, <code>/alert-audit</code>, <code>/changes</code>, <code>/blast-radius</code>, <code>/security-audit</code>, <code>/maintenance</code>, <code>/playbook</code>, <code>/compliance</code>, <code>/compare</code>, <code>/incident-correlate</code>, <code>/recommend-alerts</code>, <code>/regression-check</code>, <code>/upgrade-check</code>, <code>/migrate</code>, <code>/topology</code>, <code>/rule</code>. Add your own custom <code>/commands</code> below.</p>
                <div id="runbooks-container" style="display:flex;flex-direction:column;gap:8px;"></div>
                <input type="hidden" name="custom_runbooks_json" id="custom_runbooks_json" value="[]">
            </div>
        </div>

        {{-- 7. NOC Skills Library (Editable Starter & Custom SOPs) --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <strong><i class="fa fa-book"></i> 7. NOC Skills Library (Editable SOPs)</strong>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="label label-info">{{ count($skills ?? []) }} skills</span>
                    <button type="button" id="btn-restore-skills" class="btn btn-default btn-xs" title="Restore any deleted starter skills without overwriting your custom skills"><i class="fa fa-undo"></i> Restore Starters</button>
                </div>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">
                    Reusable standard operating procedures automatically injected when a user's question matches their triggers (and callable via <code>skills_list</code> / <code>skill_get</code>). Every skill can be edited, toggled, or deleted.
                </p>
                <div id="skills-list-container" style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                    @foreach(($skills ?? []) as $sk)
                        <div class="skill-row" data-skill-id="{{ $sk['id'] }}" style="border:1px solid rgba(128,128,128,0.25);border-radius:6px;padding:8px 10px;display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
                            <div style="flex:1;min-width:0;">
                                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <label style="margin:0;cursor:pointer;font-weight:700;">
                                        <input type="checkbox" class="skill-toggle-cb" data-id="{{ $sk['id'] }}" @checked(! empty($sk['enabled']))>
                                        {{ $sk['name'] }}
                                    </label>
                                    <code>{{ $sk['id'] }}</code>
                                </div>
                                <div class="text-muted" style="font-size:12px;margin-top:2px;">{{ $sk['description'] ?? '' }}</div>
                                @if(! empty($sk['triggers']))
                                    <div style="font-size:11px;margin-top:3px;opacity:0.85;">Triggers: <code>{{ implode(', ', (array) $sk['triggers']) }}</code></div>
                                @endif
                            </div>
                            <div style="display:flex;gap:4px;flex-shrink:0;">
                                <button type="button" class="btn btn-default btn-xs skill-edit-btn"
                                        data-id="{{ $sk['id'] }}"
                                        data-name="{{ $sk['name'] }}"
                                        data-desc="{{ $sk['description'] ?? '' }}"
                                        data-triggers="{{ implode(', ', (array) ($sk['triggers'] ?? [])) }}"
                                        data-instructions="{{ $sk['instructions'] ?? '' }}">
                                    <i class="fa fa-pencil"></i> Edit
                                </button>
                                <button type="button" class="btn btn-danger btn-xs skill-del-btn" data-id="{{ $sk['id'] }}" title="Delete skill">&times;</button>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div style="border:1px dashed rgba(128,128,128,0.35);border-radius:6px;padding:10px 12px;">
                    <strong style="font-size:12px;display:block;margin-bottom:8px;"><i class="fa fa-plus-circle"></i> Add / Edit Custom NOC Skill</strong>
                    <input type="hidden" id="skill-form-id" value="">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Skill Name</label>
                                <input type="text" id="skill-form-name" class="form-control input-sm" placeholder="e.g. WAN Circuit Failover SOP">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Trigger Keywords <small class="text-muted">(comma-separated)</small></label>
                                <input type="text" id="skill-form-triggers" class="form-control input-sm" placeholder="wan, isp, dia, failover, bgp">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Short Description</label>
                                <input type="text" id="skill-form-desc" class="form-control input-sm" placeholder="Step-by-step SOP for WAN circuit incidents">
                            </div>
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label style="font-size:11px;">SOP Instructions (Markdown steps &amp; tool names)</label>
                        <textarea id="skill-form-instructions" class="form-control input-sm" rows="4" placeholder="1. Check bgp_list and device_ports for the WAN interface...&#10;2. Inspect oxidized_diff and plugin_graylog_device_logs..."></textarea>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <button type="button" id="btn-save-skill" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Custom Skill</button>
                        <button type="button" id="btn-reset-skill" class="btn btn-default btn-sm">Clear</button>
                        <span id="skill-form-status" style="font-size:12px;"></span>
                    </div>
                </div>
            </div>
        </div>

        {{-- 8. AI Agent Personas (Editable Roles) --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                <strong><i class="fa fa-user-secret"></i> 8. AI Agent Personas (Editable Chat Roles)</strong>
                <div style="display:flex;align-items:center;gap:6px;">
                    <span class="label label-info">{{ count($personas ?? []) }} personas</span>
                    <button type="button" id="btn-restore-personas" class="btn btn-default btn-xs" title="Restore any deleted starter personas without overwriting your custom personas"><i class="fa fa-undo"></i> Restore Starters</button>
                </div>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">
                    Personas appear in the chat selector dropdown and control who the AI acts as (its role instructions and optional preferred LLM model profile). Rename, edit, add, or delete any persona below.
                </p>
                <div id="personas-list-container" style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                    @foreach(($personas ?? []) as $p)
                        <div class="persona-row" data-persona-id="{{ $p['id'] }}" style="border:1px solid rgba(128,128,128,0.25);border-radius:6px;padding:8px 10px;display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
                            <div style="flex:1;min-width:0;">
                                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <strong>{{ $p['name'] }}</strong>
                                    <code>{{ $p['id'] }}</code>
                                    @if(! empty($p['model_profile']))
                                        <span class="label label-default" style="font-size:10px;">Model: {{ $p['model_profile'] }}</span>
                                    @endif
                                </div>
                                @if(! empty($p['description']))
                                    <div class="text-muted" style="font-size:12px;margin-top:2px;">{{ $p['description'] }}</div>
                                @endif
                                @if(! empty($p['instructions']))
                                    <div style="font-size:11px;margin-top:3px;opacity:0.85;white-space:pre-wrap;">{{ $p['instructions'] }}</div>
                                @endif
                            </div>
                            <div style="display:flex;gap:4px;flex-shrink:0;">
                                <button type="button" class="btn btn-default btn-xs persona-edit-btn"
                                        data-id="{{ $p['id'] }}"
                                        data-name="{{ $p['name'] }}"
                                        data-desc="{{ $p['description'] ?? '' }}"
                                        data-instructions="{{ $p['instructions'] ?? '' }}"
                                        data-model="{{ $p['model_profile'] ?? '' }}">
                                    <i class="fa fa-pencil"></i> Edit
                                </button>
                                <button type="button" class="btn btn-danger btn-xs persona-del-btn" data-id="{{ $p['id'] }}" title="Delete persona">&times;</button>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div style="border:1px dashed rgba(128,128,128,0.35);border-radius:6px;padding:10px 12px;">
                    <strong style="font-size:12px;display:block;margin-bottom:8px;"><i class="fa fa-plus-circle"></i> Add / Edit AI Persona</strong>
                    <input type="hidden" id="persona-form-id" value="">
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Display Name</label>
                                <input type="text" id="persona-form-name" class="form-control input-sm" placeholder="e.g. WAN & BGP Architect">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Short Description</label>
                                <input type="text" id="persona-form-desc" class="form-control input-sm" placeholder="Focused on ISP circuits, BGP & peering">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Preferred Model Profile <small class="text-muted">(optional)</small></label>
                                <select id="persona-form-model" class="form-control input-sm">
                                    <option value="">Use chat / user default</option>
                                    @foreach(($modelChoices ?? []) as $mc)
                                        @if(($mc['id'] ?? '') !== 'default')
                                            <option value="{{ $mc['id'] }}">{{ $mc['label'] }}</option>
                                        @endif
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label style="font-size:11px;">Persona Role Instructions <small class="text-muted">(injected into system prompt when selected)</small></label>
                        <textarea id="persona-form-instructions" class="form-control input-sm" rows="3" placeholder="Act as a Senior WAN & BGP Engineer. Always check bgp_list, port_errors, and Nautobot circuits..."></textarea>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <button type="button" id="btn-save-persona" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Persona</button>
                        <button type="button" id="btn-reset-persona" class="btn btn-default btn-sm">Clear</button>
                        <span id="persona-form-status" style="font-size:12px;"></span>
                    </div>
                </div>
            </div>
        </div>
        </div>

        <div class="ai-tab-pane" data-tab="digest" style="display:none;">
        {{-- Proactive NOC Digest & Alert Auto-Triage Webhook --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong><i class="fa fa-bell-o"></i> Proactive NOC Digest &amp; Alert Auto-Triage Webhook</strong>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">
                    Configure a Slack, Microsoft Teams, Telegram, or generic JSON webhook to receive scheduled briefings via
                    <code>php artisan ai:digest</code> or alert auto-triage via <code>php artisan ai:triage-alert &lt;alert_id&gt;</code>.
                </p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="digest_webhook_url">Webhook URL</label>
                            <input type="url" class="form-control input-sm" id="digest_webhook_url" name="digest_webhook_url"
                                   value="{{ old('digest_webhook_url', $settings['digest_webhook_url'] ?? '') }}"
                                   placeholder="https://hooks.slack.com/services/...">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="digest_webhook_channel">Channel Format</label>
                            @php $dCh = old('digest_webhook_channel', $settings['digest_webhook_channel'] ?? 'slack'); @endphp
                            <select class="form-control input-sm" id="digest_webhook_channel" name="digest_webhook_channel">
                                <option value="slack" {{ $dCh === 'slack' ? 'selected' : '' }}>Slack</option>
                                <option value="teams" {{ $dCh === 'teams' ? 'selected' : '' }}>Microsoft Teams</option>
                                <option value="telegram" {{ $dCh === 'telegram' ? 'selected' : '' }}>Telegram Bot API</option>
                                <option value="generic" {{ $dCh === 'generic' ? 'selected' : '' }}>Generic JSON</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="digest_telegram_chat_id">Telegram Chat ID <small class="text-muted">(optional)</small></label>
                            <input type="text" class="form-control input-sm" id="digest_telegram_chat_id" name="digest_telegram_chat_id"
                                   value="{{ old('digest_telegram_chat_id', $settings['digest_telegram_chat_id'] ?? '') }}"
                                   placeholder="-1001234567890">
                        </div>
                    </div>
                </div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <button type="button" id="btn-test-digest" class="btn btn-default btn-xs">
                        <i class="fa fa-paper-plane"></i> Send Test Webhook
                    </button>
                    <button type="button" id="btn-run-digest-now" class="btn btn-primary btn-xs">
                        <i class="fa fa-bolt"></i> Run &amp; Send 24h Digest Now
                    </button>
                    <span id="digest-test-result" style="font-size:12px;"></span>
                </div>
                <pre id="digest-run-preview" style="display:none;margin-top:10px;max-height:260px;overflow-y:auto;font-size:11px;white-space:pre-wrap;"></pre>
                <p class="help-block" style="margin-bottom:0;margin-top:8px;font-size:11px;">
                    Daily digest cron: <code>30 7 * * * cd /opt/librenms &amp;&amp; php artisan ai:digest</code><br>
                    Autonomous alert watcher cron: <code>*/5 * * * * cd /opt/librenms &amp;&amp; php artisan ai:watch</code><br>
                    Weekly security &amp; capacity scorecard: <code>0 8 * * 1 cd /opt/librenms &amp;&amp; php artisan ai:security-report</code>
                </p>
            </div>
        </div>

        {{-- Incident Ticketing Integration (Jira / ServiceNow / GLPI / Webhook) --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong><i class="fa fa-ticket"></i> Incident Ticketing Integration (1-Click Create Ticket)</strong>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="ticket_provider">Ticketing Platform</label>
                            @php $tkProv = old('ticket_provider', $settings['ticket_provider'] ?? 'none'); @endphp
                            <select class="form-control input-sm" id="ticket_provider" name="ticket_provider">
                                <option value="none" {{ $tkProv === 'none' ? 'selected' : '' }}>Disabled</option>
                                <option value="jira" {{ $tkProv === 'jira' ? 'selected' : '' }}>Jira (Cloud / Server)</option>
                                <option value="servicenow" {{ $tkProv === 'servicenow' ? 'selected' : '' }}>ServiceNow</option>
                                <option value="glpi" {{ $tkProv === 'glpi' ? 'selected' : '' }}>GLPI</option>
                                <option value="webhook" {{ $tkProv === 'webhook' ? 'selected' : '' }}>Generic Webhook</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            <label for="ticket_url">Base URL / Webhook URL</label>
                            <input type="url" class="form-control input-sm" id="ticket_url" name="ticket_url"
                                   value="{{ old('ticket_url', $settings['ticket_url'] ?? '') }}"
                                   placeholder="https://yourcompany.atlassian.net  or  https://glpi.corp">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            <label for="ticket_project">Project Key <small class="text-muted">(Jira)</small></label>
                            <input type="text" class="form-control input-sm" id="ticket_project" name="ticket_project"
                                   value="{{ old('ticket_project', $settings['ticket_project'] ?? '') }}" placeholder="NOC">
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="ticket_username">Username / Email <small class="text-muted">(Jira/SNOW)</small></label>
                            <input type="text" class="form-control input-sm" id="ticket_username" name="ticket_username"
                                   value="{{ old('ticket_username', $settings['ticket_username'] ?? '') }}" placeholder="noc@company.com">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="ticket_api_token">API Token / Password <small class="text-muted">(encrypted)</small></label>
                            <input type="password" class="form-control input-sm" id="ticket_api_token" name="ticket_api_token"
                                   placeholder="{{ !empty($settings['has_db_ticket_token']) ? '•••••••• (saved — leave blank to keep)' : 'API token or user_token' }}"
                                   autocomplete="new-password">
                            @if(!empty($settings['has_db_ticket_token']))
                                <label style="font-weight:normal;margin-top:3px;font-size:11px;">
                                    <input type="checkbox" name="clear_ticket_token" value="1"> Clear saved ticket token
                                </label>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group" style="margin-bottom:0;">
                            <label for="ticket_glpi_app_token">GLPI App-Token <small class="text-muted">(GLPI only)</small></label>
                            <input type="text" class="form-control input-sm" id="ticket_glpi_app_token" name="ticket_glpi_app_token"
                                   value="{{ old('ticket_glpi_app_token', $settings['ticket_glpi_app_token'] ?? '') }}" placeholder="Optional GLPI App-Token">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        {{-- Two-Way ChatOps Webhook (Slack / Telegram / Generic) --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong><i class="fa fa-comments-o"></i> Two-Way ChatOps Webhook (Slack / Telegram / API)</strong>
            </div>
            <div class="panel-body">
                <div class="checkbox" style="margin-top:0;">
                    <label>
                        <input type="checkbox" name="chatops_enabled" value="1" @checked(old('chatops_enabled', $settings['chatops_enabled'] ?? false))>
                        <strong>Enable Two-Way ChatOps Endpoint</strong> (<code>POST {{ url('/plugin/ai/chatops/webhook') }}</code> — strictly read-only)
                    </label>
                </div>
                <div class="form-group" style="margin-bottom:4px;">
                    <label for="chatops_token">Shared Secret Token <small class="text-muted">(encrypted; pass via Bearer header, X-AI-ChatOps-Token, or token param)</small></label>
                    <input type="password" class="form-control input-sm" id="chatops_token" name="chatops_token"
                           placeholder="{{ !empty($settings['has_db_chatops_token']) ? '•••••••• (saved — leave blank to keep)' : 'Paste a strong random secret token' }}"
                           autocomplete="new-password">
                    @if(!empty($settings['has_db_chatops_token']))
                        <label style="font-weight:normal;margin-top:3px;font-size:11px;">
                            <input type="checkbox" name="clear_chatops_token" value="1"> Clear saved ChatOps token
                        </label>
                    @endif
                </div>
                <p class="help-block" style="margin-bottom:0;font-size:11px;">
                    Accepts Slack Slash Commands (<code>command</code> + <code>text</code>), Telegram Bot webhooks (<code>message.text</code>), or generic JSON (<code>{"question": "..."}</code>).
                </p>
            </div>
        </div>

        {{-- Scheduled Custom AI Automations --}}
        <div class="panel panel-default">
            <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                <strong><i class="fa fa-clock-o"></i> Scheduled Custom AI Automations</strong>
                <span class="label label-info">{{ count($scheduledJobs ?? []) }} jobs</span>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top:0;">
                    Define recurring custom AI prompts evaluated by cron: <code>* * * * * librenms cd /opt/librenms &amp;&amp; php artisan ai:run-schedules</code>. Results are saved to the <strong>Auto Feed</strong> inbox and optionally sent to your Digest Webhook.
                </p>

                <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:14px;">
                    @forelse(($scheduledJobs ?? []) as $job)
                        <div style="border:1px solid rgba(128,128,128,0.25);border-radius:6px;padding:8px 10px;display:flex;justify-content:space-between;align-items:flex-start;gap:10px;">
                            <div style="flex:1;min-width:0;">
                                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                                    <label style="margin:0;cursor:pointer;font-weight:700;">
                                        <input type="checkbox" class="sched-toggle-cb" data-id="{{ $job['id'] }}" @checked(! empty($job['enabled']))>
                                        {{ $job['name'] }}
                                    </label>
                                    <code>{{ $job['cron'] }}</code>
                                    @if(! empty($job['send_webhook']))
                                        <span class="label label-info" style="font-size:10px;">Webhook</span>
                                    @endif
                                    <span class="text-muted" style="font-size:11px;">Last: {{ $job['last_status'] ?? 'never' }} {{ ! empty($job['last_run_at']) ? '('.$job['last_run_at'].')' : '' }}</span>
                                </div>
                                <div class="text-muted" style="font-size:12px;margin-top:2px;">{{ $job['prompt'] }}</div>
                            </div>
                            <div style="display:flex;gap:4px;flex-shrink:0;">
                                <button type="button" class="btn btn-success btn-xs sched-run-btn" data-id="{{ $job['id'] }}" title="Run this automation now"><i class="fa fa-play"></i> Run</button>
                                <button type="button" class="btn btn-default btn-xs sched-edit-btn"
                                        data-id="{{ $job['id'] }}"
                                        data-name="{{ $job['name'] }}"
                                        data-cron="{{ $job['cron'] }}"
                                        data-prompt="{{ $job['prompt'] }}"
                                        data-webhook="{{ ! empty($job['send_webhook']) ? '1' : '0' }}">
                                    <i class="fa fa-pencil"></i> Edit
                                </button>
                                <button type="button" class="btn btn-danger btn-xs sched-del-btn" data-id="{{ $job['id'] }}">&times;</button>
                            </div>
                        </div>
                    @empty
                        <p class="text-muted" style="font-size:12px;margin:0;">No custom scheduled AI automations yet. Add one below.</p>
                    @endforelse
                </div>

                <div style="border:1px dashed rgba(128,128,128,0.35);border-radius:6px;padding:10px 12px;">
                    <strong style="font-size:12px;display:block;margin-bottom:8px;"><i class="fa fa-plus-circle"></i> Add / Edit Scheduled Automation</strong>
                    <input type="hidden" id="sched-form-id" value="">
                    <div class="row">
                        <div class="col-md-5">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">Job Name</label>
                                <input type="text" id="sched-form-name" class="form-control input-sm" placeholder="e.g. Friday Optics & Oxidized Drift Check">
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group" style="margin-bottom:8px;">
                                <label style="font-size:11px;">5-Field Cron <small class="text-muted">(min hr dom mon dow)</small></label>
                                <input type="text" id="sched-form-cron" class="form-control input-sm" value="0 8 * * 1" placeholder="0 8 * * 1">
                            </div>
                        </div>
                        <div class="col-md-3" style="padding-top:22px;">
                            <label style="font-weight:normal;font-size:12px;">
                                <input type="checkbox" id="sched-form-webhook" checked> Send to Webhook
                            </label>
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label style="font-size:11px;">AI Prompt / Instruction</label>
                        <textarea id="sched-form-prompt" class="form-control input-sm" rows="3" placeholder="Run oxidized_fleet_drift across all aos8 switches and fleet_capacity_scan for optics below -10 dBm. Summarize findings in a table."></textarea>
                    </div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <button type="button" id="btn-save-sched" class="btn btn-primary btn-sm"><i class="fa fa-save"></i> Save Schedule</button>
                        <button type="button" id="btn-reset-sched" class="btn btn-default btn-sm">Clear</button>
                        <span id="sched-form-status" style="font-size:12px;"></span>
                    </div>
                </div>
            </div>
        </div>
        </div>

        <div id="ai-save-bar" style="margin-top: 12px;">
            <button type="submit" class="btn btn-primary">
                <i class="fa fa-save"></i> Save Settings
            </button>
        </div>
    </form>

    <div class="ai-tab-pane" data-tab="usage" style="display:none;">
    {{-- 7. Token Usage Statistics (Global & Per-User) --}}
    @php
        $uTotals = $usageStats['totals'] ?? [];
        $uUsers = $usageStats['users'] ?? [];
        $uModels = $usageStats['models'] ?? [];
    @endphp
    <div class="panel panel-default" style="margin-top: 24px;">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
            <strong><i class="fa fa-bar-chart"></i> Token Usage Statistics</strong>
            <form method="POST" action="{{ route('ai_plugin.settings.reset_usage') }}" style="margin:0;" onsubmit="return confirm('Reset all LibreNMS AI token usage statistics?');">
                @csrf
                <button type="submit" class="btn btn-danger btn-xs"><i class="fa fa-trash"></i> Reset Stats</button>
            </form>
        </div>
        <div class="panel-body">
            <div class="row" style="margin-bottom: 14px;">
                <div class="col-sm-3">
                    <div class="well well-sm text-center" style="margin-bottom:6px;">
                        <div class="text-muted" style="font-size:11px;">Total Tokens</div>
                        <div style="font-size:20px;font-weight:700;">{{ number_format((int) ($uTotals['total_tokens'] ?? 0)) }}</div>
                        <div class="text-muted" style="font-size:10px;">
                            In: {{ number_format((int) ($uTotals['prompt_tokens'] ?? 0)) }} · Out: {{ number_format((int) ($uTotals['completion_tokens'] ?? 0)) }}
                        </div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="well well-sm text-center" style="margin-bottom:6px;">
                        <div class="text-muted" style="font-size:11px;">Total Requests</div>
                        <div style="font-size:20px;font-weight:700;">{{ number_format((int) ($uTotals['requests'] ?? 0)) }}</div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="well well-sm text-center" style="margin-bottom:6px;">
                        <div class="text-muted" style="font-size:11px;">MCP &amp; Plugin Tool Calls</div>
                        <div style="font-size:20px;font-weight:700;">{{ number_format((int) ($uTotals['tool_calls'] ?? 0)) }}</div>
                    </div>
                </div>
                <div class="col-sm-3">
                    <div class="well well-sm text-center" style="margin-bottom:6px;">
                        <div class="text-muted" style="font-size:11px;">Active Users</div>
                        <div style="font-size:20px;font-weight:700;">{{ count($uUsers) }}</div>
                    </div>
                </div>
            </div>

            <h5 style="font-weight:700;margin-top:4px;">Usage by User</h5>
            @if(count($uUsers) === 0)
                <p class="text-muted" style="font-size:12px;">No usage recorded yet.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-striped table-condensed" style="font-size:12px;">
                        <thead>
                            <tr>
                                <th>User</th>
                                <th class="text-right">Requests</th>
                                <th class="text-right">Prompt Tokens</th>
                                <th class="text-right">Completion Tokens</th>
                                <th class="text-right">Total Tokens</th>
                                <th class="text-right">Tool Calls</th>
                                <th>Top Model</th>
                                <th>Last Used (UTC)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($uUsers as $uRow)
                                <tr>
                                    <td><strong>{{ $uRow['username'] ?? ('user_'.$uRow['user_id']) }}</strong></td>
                                    <td class="text-right">{{ number_format((int) ($uRow['requests'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format((int) ($uRow['prompt_tokens'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format((int) ($uRow['completion_tokens'] ?? 0)) }}</td>
                                    <td class="text-right"><strong>{{ number_format((int) ($uRow['total_tokens'] ?? 0)) }}</strong></td>
                                    <td class="text-right">{{ number_format((int) ($uRow['tool_calls'] ?? 0)) }}</td>
                                    <td><code>{{ $uRow['top_model'] ?: '—' }}</code></td>
                                    <td class="text-muted">{{ $uRow['last_used_at'] ? substr((string) $uRow['last_used_at'], 0, 19) : '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif

            @if(count($uModels) > 0)
                <h5 style="font-weight:700;margin-top:14px;">Usage by Model</h5>
                <div class="table-responsive">
                    <table class="table table-condensed" style="font-size:12px;margin-bottom:0;">
                        <thead>
                            <tr>
                                <th>Model</th>
                                <th class="text-right">Requests</th>
                                <th class="text-right">Prompt Tokens</th>
                                <th class="text-right">Completion Tokens</th>
                                <th class="text-right">Total Tokens</th>
                                <th class="text-right">Est. Cost (USD)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($uModels as $mRow)
                                <tr>
                                    <td><code>{{ $mRow['model'] ?? 'unknown' }}</code></td>
                                    <td class="text-right">{{ number_format((int) ($mRow['requests'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format((int) ($mRow['prompt_tokens'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format((int) ($mRow['completion_tokens'] ?? 0)) }}</td>
                                    <td class="text-right"><strong>{{ number_format((int) ($mRow['total_tokens'] ?? 0)) }}</strong></td>
                                    <td class="text-right"><strong>${{ number_format((float) ($mRow['estimated_cost_usd'] ?? 0), 3) }}</strong></td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <th colspan="5" class="text-right">Total Estimated Spend (approx.):</th>
                                <th class="text-right">${{ number_format((float) ($uTotals['estimated_cost_usd'] ?? 0), 3) }}</th>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </div>
    </div>

    {{-- 8. Global Learned Knowledge Base & Saved Query Patterns --}}
    <div class="panel panel-default" style="margin-top: 20px;">
        <div class="panel-heading">
            <strong><i class="fa fa-lightbulb-o"></i> Learned Knowledge Base &amp; Query Patterns (Global)</strong>
        </div>
        <div class="panel-body">
            <div style="display:flex;gap:6px;margin-bottom:12px;">
                <input type="text" id="settings-kb-new-rule" class="form-control input-sm" placeholder="Add a new global rule (e.g. Alcatel switches at Berlin log to Graylog only)...">
                <button type="button" id="settings-kb-add-btn" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add Global Rule</button>
            </div>
            <h5 style="font-weight:700;margin-top:0;">Approved Global Rules ({{ count($globalLearnedRules ?? []) }})</h5>
            @if(count($globalLearnedRules ?? []) === 0)
                <p class="text-muted" style="font-size:12px;">No global learned rules yet. Use the <strong>Remember</strong> button or approve a <strong>Suggested Hint</strong> in chat to add rules here.</p>
            @else
                <ul class="list-group" style="font-size:12px;">
                    @foreach($globalLearnedRules as $r)
                        <li class="list-group-item" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                            <div>
                                @if(($r['source'] ?? '') === 'ai_auto')
                                    <span class="label label-info" style="font-size:10px;margin-right:4px;">AI-saved</span>
                                @else
                                    <span class="label label-default" style="font-size:10px;margin-right:4px;">Manual</span>
                                @endif
                                {{ $r['text'] ?? '' }}
                                <span class="text-muted" style="font-size:11px;"> — by {{ $r['created_by'] ?? 'admin' }}</span>
                            </div>
                            <button type="button" class="btn btn-danger btn-xs kb-del-rule" data-id="{{ $r['id'] ?? '' }}">&times;</button>
                        </li>
                    @endforeach
                </ul>
            @endif

            <h5 style="font-weight:700;margin-top:14px;">Saved Few-Shot Query Patterns ({{ count($globalQueryPatterns ?? []) }})</h5>
            @if(count($globalQueryPatterns ?? []) === 0)
                <p class="text-muted" style="font-size:12px;margin-bottom:0;">No saved query patterns yet. Click <strong>Save Pattern</strong> on any great AI answer in chat to teach the AI which tools to run for similar questions.</p>
            @else
                <ul class="list-group" style="font-size:12px;margin-bottom:0;">
                    @foreach($globalQueryPatterns as $pat)
                        <li class="list-group-item" style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                            <div>
                                <strong>"{{ $pat['question'] ?? '' }}"</strong>
                                <div style="margin-top:2px;">Tools: <code>{{ implode(' -> ', (array) ($pat['tools'] ?? [])) }}</code></div>
                            </div>
                            <button type="button" class="btn btn-danger btn-xs kb-del-pattern" data-id="{{ $pat['id'] ?? '' }}">&times;</button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- 8b. AI Answer Feedback & Quality Analytics + Shared Snapshots --}}
    @php
        $fbStats = $feedbackStats ?? ['total' => 0, 'up' => 0, 'down' => 0, 'helpful_pct' => 0, 'avg_steps' => 0, 'by_model' => [], 'top_skills' => [], 'recent_negative' => []];
        $sharedList = $sharedSnapshots ?? [];
    @endphp
    <div class="panel panel-default" style="margin-top: 20px;">
        <div class="panel-heading">
            <strong><i class="fa fa-thumbs-up"></i> AI Answer Quality Analytics &amp; Shared Snapshots</strong>
        </div>
        <div class="panel-body">
            <div class="row" style="margin-bottom: 12px;">
                <div class="col-md-3">
                    <div class="well well-sm" style="margin-bottom:0;text-align:center;">
                        <div style="font-size:20px;font-weight:700;">{{ $fbStats['helpful_pct'] }}%</div>
                        <div class="text-muted" style="font-size:11px;">Helpful Rate ({{ $fbStats['up'] }} 👍 / {{ $fbStats['down'] }} 👎)</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="well well-sm" style="margin-bottom:0;text-align:center;">
                        <div style="font-size:20px;font-weight:700;">{{ $fbStats['total'] }}</div>
                        <div class="text-muted" style="font-size:11px;">Total Rated Answers</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="well well-sm" style="margin-bottom:0;text-align:center;">
                        <div style="font-size:20px;font-weight:700;">{{ $fbStats['avg_steps'] }}</div>
                        <div class="text-muted" style="font-size:11px;">Avg Tool Calls / Rated Reply</div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="well well-sm" style="margin-bottom:0;text-align:center;">
                        <div style="font-size:20px;font-weight:700;">{{ count($sharedList) }}</div>
                        <div class="text-muted" style="font-size:11px;">Recent Shared Snapshots</div>
                    </div>
                </div>
            </div>

            @if(! empty($fbStats['by_model']))
                <h5 style="font-weight:700;">Helpfulness by Model Profile</h5>
                <table class="table table-condensed table-bordered" style="font-size:12px;">
                    <thead><tr><th>Model Profile</th><th class="text-right">👍</th><th class="text-right">👎</th><th class="text-right">Helpful %</th></tr></thead>
                    <tbody>
                        @foreach($fbStats['by_model'] as $bm)
                            <tr>
                                <td><code>{{ $bm['model'] }}</code></td>
                                <td class="text-right">{{ $bm['up'] }}</td>
                                <td class="text-right">{{ $bm['down'] }}</td>
                                <td class="text-right"><strong>{{ $bm['helpful_pct'] }}%</strong></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if(! empty($fbStats['recent_negative']))
                <h5 style="font-weight:700;">Recent 👎 Feedback Notes</h5>
                <ul class="list-group" style="font-size:12px;">
                    @foreach($fbStats['recent_negative'] as $neg)
                        <li class="list-group-item">
                            <span class="label label-warning">{{ $neg['model'] ?? 'default' }}</span>
                            <strong>{{ $neg['username'] ?? 'noc' }}</strong>:
                            {{ ($neg['reason'] ?? '') !== '' ? $neg['reason'] : '(no comment provided)' }}
                            <span class="text-muted" style="font-size:11px;"> — {{ $neg['ts'] ?? '' }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            @if($sharedList !== [])
                <h5 style="font-weight:700;margin-top:12px;">Recent Shareable Team Snapshots</h5>
                <ul class="list-group" style="font-size:12px;margin-bottom:0;">
                    @foreach($sharedList as $sh)
                        <li class="list-group-item" style="display:flex;justify-content:space-between;align-items:center;">
                            <div>
                                <a href="{{ route('ai_plugin.share.view', ['shareId' => $sh['id']]) }}" target="_blank" rel="noopener">
                                    <strong>{{ $sh['title'] }}</strong>
                                </a>
                                <span class="text-muted" style="font-size:11px;"> — by {{ $sh['created_by'] }} ({{ $sh['created_at'] }})</span>
                            </div>
                            <code>{{ $sh['id'] }}</code>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    {{-- 8c. AI Configuration Backup & Restore (Export / Import JSON) --}}
    <div class="panel panel-default" style="margin-top: 20px;">
        <div class="panel-heading">
            <strong><i class="fa fa-archive"></i> AI Configuration Backup &amp; Restore (JSON)</strong>
        </div>
        <div class="panel-body">
            <p class="help-block" style="margin-top:0;">
                Export or restore all your <strong>NOC Skills, AI Personas, Scheduled Automations, Global Team Memories, and Custom Runbooks</strong> as a single JSON bundle (encrypted API keys and passwords are excluded for security).
            </p>
            <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                <a href="{{ route('ai_plugin.settings.backup.export') }}" class="btn btn-default btn-sm">
                    <i class="fa fa-download"></i> Export Backup JSON
                </a>
                <form method="POST" action="{{ route('ai_plugin.settings.backup.import') }}" enctype="multipart/form-data" style="display:flex;align-items:center;gap:8px;margin:0;">
                    @csrf
                    <input type="file" name="backup_file" accept=".json,application/json" required style="font-size:12px;">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-upload"></i> Import Backup JSON</button>
                </form>
            </div>
        </div>
    </div>
    </div>

    <div class="ai-tab-pane" data-tab="manuals" style="display:none;">
    {{-- 9. Global Vendor Manual & Release Notes Library (SQLite FTS5) --}}
    <div class="panel panel-default">
        <div class="panel-heading">
            <strong><i class="fa fa-book"></i> Global Vendor Manual &amp; Release Notes Library (SQLite FTS5)</strong>
        </div>
        <div class="panel-body">
            <p class="help-block" style="margin-top:0;">
                Index hundreds-of-pages vendor PDF manuals &amp; release notes (Alcatel-Lucent <code>aos6</code> / <code>aos8</code>, <code>hpe</code>, <code>huawei</code>, <code>cisco</code>, <code>fortios</code>) once. LibreNMS AI automatically searches them on demand via <code>knowledge_search_manuals</code> and cites exact page numbers.
                For very large folders, you can also run: <code>php artisan ai:index-manuals /tmp/manuals</code>
            </p>

            <div class="row" style="margin-bottom: 14px;">
                <div class="col-md-6">
                    <form method="POST" action="{{ route('ai_plugin.settings.manuals.scan') }}" style="padding:10px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;">
                        @csrf
                        <div style="font-weight:700;margin-bottom:6px;font-size:12px;">Bulk Index Local Folder</div>
                        <div class="form-group" style="margin-bottom:6px;">
                            <input type="text" name="folder_path" class="form-control input-sm" placeholder="/tmp/manuals" required>
                        </div>
                        <div style="display:flex;gap:6px;align-items:center;">
                            <input type="text" name="vendor" class="form-control input-sm" placeholder="Vendor tag (blank = auto-detect: aos6/aos8/hpe/huawei)" style="flex:1;">
                            <label style="margin:0;font-size:11px;font-weight:normal;white-space:nowrap;"><input type="checkbox" name="force" value="1"> Force</label>
                            <button type="submit" class="btn btn-info btn-sm"><i class="fa fa-folder-open"></i> Scan</button>
                        </div>
                    </form>
                </div>
                <div class="col-md-6">
                    <form method="POST" action="{{ route('ai_plugin.settings.manuals.upload') }}" enctype="multipart/form-data" style="padding:10px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;">
                        @csrf
                        <div style="font-weight:700;margin-bottom:6px;font-size:12px;">Upload Single Manual (PDF / TXT / MD)</div>
                        <div class="form-group" style="margin-bottom:6px;">
                            <input type="file" name="manual_file" class="form-control input-sm" accept=".pdf,.txt,.md" required>
                        </div>
                        <div style="display:flex;gap:6px;align-items:center;">
                            <input type="text" name="vendor" class="form-control input-sm" placeholder="Vendor tag (blank = auto-detect)" style="flex:1;">
                            <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-upload"></i> Index</button>
                        </div>
                    </form>
                </div>
            </div>

            <div style="margin-bottom:14px;padding:10px;border:1px solid rgba(128,128,128,0.22);border-radius:6px;background:rgba(128,128,128,0.04);">
                <div style="font-weight:700;margin-bottom:6px;font-size:12px;"><i class="fa fa-search"></i> Test Manual Search</div>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                    <input type="text" id="man-search-q" class="form-control input-sm" placeholder="Search indexed manuals (e.g. virtual-chassis, linkagg lacp, known issues)..." style="flex:1;min-width:220px;">
                    <input type="text" id="man-search-vendor" class="form-control input-sm" placeholder="Vendor filter (optional)" style="width:160px;">
                    <button type="button" id="btn-search-manuals" class="btn btn-default btn-sm"><i class="fa fa-search"></i> Search</button>
                </div>
                <div id="man-search-results" style="margin-top:8px;font-size:12px;"></div>
            </div>

            <h5 style="font-weight:700;">Indexed Manuals ({{ count($indexedManuals ?? []) }})</h5>
            @if(count($indexedManuals ?? []) === 0)
                <p class="text-muted" style="font-size:12px;margin-bottom:0;">No global vendor manuals indexed yet.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-striped table-condensed" style="font-size:12px;margin-bottom:0;">
                        <thead>
                            <tr>
                                <th>Filename</th>
                                <th>Vendor / OS</th>
                                <th>Type</th>
                                <th class="text-right">Pages</th>
                                <th class="text-right">Chunks</th>
                                <th class="text-right">Size</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($indexedManuals as $man)
                                <tr>
                                    <td><strong>{{ $man['filename'] ?? '' }}</strong></td>
                                    <td><span class="label label-info">{{ $man['vendor'] ?? 'general' }}</span></td>
                                    <td><code>{{ $man['doc_type'] ?? 'manual' }}</code></td>
                                    <td class="text-right">{{ number_format((int) ($man['page_count'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format((int) ($man['chunk_count'] ?? 0)) }}</td>
                                    <td class="text-right">{{ number_format(((int) ($man['file_size'] ?? 0)) / 1048576, 1) }} MB</td>
                                    <td class="text-right">
                                        <button type="button" class="btn btn-danger btn-xs man-del-btn" data-id="{{ $man['id'] ?? '' }}">&times;</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </div>
    </div>
</div>

<script>
(function () {
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());

    // Tab navigation with hash & localStorage persistence
    const FORM_TABS = { connections: true, behavior: true, models: true, digest: true };
    const saveBar = document.getElementById('ai-save-bar');
    function activateSettingsTab(tabId) {
        const panes = document.querySelectorAll('.ai-tab-pane');
        let matched = false;
        panes.forEach(function (p) {
            const show = p.getAttribute('data-tab') === tabId;
            p.style.display = show ? 'block' : 'none';
            if (show) matched = true;
        });
        if (!matched) {
            tabId = 'connections';
            panes.forEach(function (p) {
                p.style.display = p.getAttribute('data-tab') === tabId ? 'block' : 'none';
            });
        }
        document.querySelectorAll('#ai-settings-tabs li').forEach(function (li) {
            const a = li.querySelector('a[data-ai-tab]');
            li.classList.toggle('active', Boolean(a && a.getAttribute('data-ai-tab') === tabId));
        });
        if (saveBar) saveBar.style.display = FORM_TABS[tabId] ? 'block' : 'none';
        try { localStorage.setItem('lnms_ai_settings_tab', tabId); } catch (e) {}
    }

    document.querySelectorAll('#ai-settings-tabs a[data-ai-tab]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            const t = a.getAttribute('data-ai-tab');
            if (t) {
                activateSettingsTab(t);
                try { history.replaceState(null, '', '#' + t); } catch (err) {}
            }
        });
    });

    const hashTab = (window.location.hash || '').replace(/^#/, '');
    let savedTab = '';
    try { savedTab = localStorage.getItem('lnms_ai_settings_tab') || ''; } catch (e) {}
    activateSettingsTab(hashTab || savedTab || 'connections');

    document.querySelectorAll('.llm-preset').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('llm_provider').value = btn.getAttribute('data-provider');
            document.getElementById('llm_base_url').value = btn.getAttribute('data-url');
            document.getElementById('llm_model').value = btn.getAttribute('data-model');
        });
    });

    async function postJson(url, payload) {
        const res = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': CSRF
            },
            body: JSON.stringify(payload)
        });
        return { ok: res.ok, data: await res.json() };
    }

    document.getElementById('btn-test-mcp').addEventListener('click', async function () {
        const out = document.getElementById('mcp-test-result');
        out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Testing MCP...';
        try {
            const { ok, data } = await postJson(@json(route('ai_plugin.settings.test_mcp')), {
                mcp_url: document.getElementById('mcp_url').value,
                mcp_bearer_token: document.getElementById('mcp_bearer_token').value,
                mcp_verify_ssl: document.getElementById('mcp_verify_ssl').checked,
                mcp_timeout: document.getElementById('mcp_timeout').value
            });
            if (ok && data.ok) {
                const ox = (data.oxidized_tools || []).length;
                const al = (data.alert_tools || []).length;
                out.innerHTML = '<span class="text-success"><strong>Connected!</strong> ' + data.server_name + ' v' + data.server_version + ' (' + data.tool_count + ' tools: ' + al + ' alert, ' + ox + ' Oxidized)</span>';
            } else {
                out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + (data.error || 'Unknown error') + '</span>';
            }
        } catch (e) {
            out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + e.message + '</span>';
        }
    });

    document.getElementById('btn-test-llm').addEventListener('click', async function () {
        const out = document.getElementById('llm-test-result');
        out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Testing LLM...';
        try {
            const { ok, data } = await postJson(@json(route('ai_plugin.settings.test_llm')), {
                llm_provider: document.getElementById('llm_provider').value,
                llm_base_url: document.getElementById('llm_base_url').value,
                llm_api_key: document.getElementById('llm_api_key').value,
                llm_model: document.getElementById('llm_model').value,
                llm_verify_ssl: document.getElementById('llm_verify_ssl').checked,
                llm_timeout: document.getElementById('llm_timeout').value
            });
            if (ok && data.ok) {
                out.innerHTML = '<span class="text-success"><strong>Connected!</strong> ' + data.model + ' replied: "' + data.reply + '"</span>';
            } else {
                out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + (data.error || 'Unknown error') + '</span>';
            }
        } catch (e) {
            out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + e.message + '</span>';
        }
    });

    document.getElementById('btn-fetch-models').addEventListener('click', async function () {
        const out = document.getElementById('llm-test-result');
        out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Fetching models...';
        try {
            const { ok, data } = await postJson(@json(route('ai_plugin.settings.models')), {
                llm_provider: document.getElementById('llm_provider').value,
                llm_base_url: document.getElementById('llm_base_url').value,
                llm_api_key: document.getElementById('llm_api_key').value,
                llm_verify_ssl: document.getElementById('llm_verify_ssl').checked
            });
            if (ok && data.ok) {
                const list = document.getElementById('llm-models-datalist');
                list.innerHTML = (data.models || []).map(function (m) {
                    return '<option value="' + m.replace(/"/g, '&quot;') + '">';
                }).join('');
                out.innerHTML = '<span class="text-success">Loaded ' + (data.models || []).length + ' models into dropdown.</span>';
            } else {
                out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + (data.error || 'Could not fetch models') + '</span>';
            }
        } catch (e) {
            out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + e.message + '</span>';
        }
    });

    @php
        $initialProfilesData = [];
        foreach ((array) ($settings['model_profiles'] ?? []) as $p) {
            if (is_array($p)) {
                $initialProfilesData[] = [
                    'id' => $p['id'] ?? '',
                    'label' => $p['label'] ?? '',
                    'provider' => $p['provider'] ?? '',
                    'base_url' => $p['base_url'] ?? '',
                    'model' => $p['model'] ?? '',
                    'has_key' => ! empty($p['has_key']),
                ];
            }
        }
        $initialExtraMcpData = [];
        foreach ((array) ($settings['extra_mcp_servers'] ?? []) as $m) {
            if (is_array($m)) {
                $initialExtraMcpData[] = [
                    'name' => $m['name'] ?? '',
                    'url' => $m['url'] ?? '',
                    'verify_ssl' => ! empty($m['verify_ssl']),
                    'has_token' => ! empty($m['has_token']),
                ];
            }
        }
        $initialRunbooksData = array_values((array) ($settings['custom_runbooks'] ?? []));
    @endphp

    // Dynamic builders for Model Profiles, Extra MCP Servers, and Custom Runbooks
    const initialProfiles = @json($initialProfilesData);
    const initialExtraMcp = @json($initialExtraMcpData);
    const initialRunbooks = @json($initialRunbooksData);

    const profilesBox = document.getElementById('profiles-container');
    const mcpBox = document.getElementById('extra-mcp-container');
    const runbooksBox = document.getElementById('runbooks-container');

    function escAttr(v) {
        return String(v || '').replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
    }

    function addProfileRow(p) {
        p = p || {};
        const row = document.createElement('div');
        row.className = 'profile-row';
        row.style.cssText = 'padding:8px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;';
        row.innerHTML =
            '<input type="hidden" data-f="id" value="' + escAttr(p.id || '') + '">' +
            '<div class="row">' +
                '<div class="col-md-3"><input type="text" class="form-control input-sm" data-f="label" placeholder="Label (e.g. Local Qwen)" value="' + escAttr(p.label) + '"></div>' +
                '<div class="col-md-3"><input type="text" class="form-control input-sm" data-f="model" placeholder="Model ID (required)" value="' + escAttr(p.model) + '"></div>' +
                '<div class="col-md-2"><select class="form-control input-sm" data-f="provider">' +
                    '<option value="">(Same provider)</option>' +
                    '<option value="openai_compatible"' + (p.provider === 'openai_compatible' ? ' selected' : '') + '>OpenAI-Compat</option>' +
                    '<option value="anthropic"' + (p.provider === 'anthropic' ? ' selected' : '') + '>Anthropic</option>' +
                    '<option value="gemini"' + (p.provider === 'gemini' ? ' selected' : '') + '>Gemini</option>' +
                '</select></div>' +
                '<div class="col-md-3"><input type="text" class="form-control input-sm" data-f="base_url" placeholder="Base URL (optional)" value="' + escAttr(p.base_url) + '"></div>' +
                '<div class="col-md-1 text-right"><button type="button" class="btn btn-danger btn-xs rm-row">&times;</button></div>' +
            '</div>' +
            '<div style="margin-top:6px;"><input type="password" class="form-control input-sm" data-f="api_key" placeholder="' + (p.has_key ? '•••••••• (saved — leave blank to keep)' : 'API Key (optional override)') + '" autocomplete="new-password"></div>';
        row.querySelector('.rm-row').addEventListener('click', function () { row.remove(); });
        profilesBox.appendChild(row);
    }

    function addMcpRow(m) {
        m = m || {};
        const row = document.createElement('div');
        row.className = 'mcp-row';
        row.style.cssText = 'padding:8px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;';
        row.innerHTML =
            '<div class="row">' +
                '<div class="col-md-2"><input type="text" class="form-control input-sm" data-f="name" placeholder="Name (proxmox)" value="' + escAttr(m.name) + '"></div>' +
                '<div class="col-md-5"><input type="url" class="form-control input-sm" data-f="url" placeholder="http://host:port/mcp" value="' + escAttr(m.url) + '"></div>' +
                '<div class="col-md-3"><input type="password" class="form-control input-sm" data-f="bearer_token" placeholder="' + (m.has_token ? '•••••••• (saved)' : 'Bearer token (optional)') + '" autocomplete="new-password"></div>' +
                '<div class="col-md-1" style="padding-top:4px;"><label style="font-size:11px;font-weight:normal;"><input type="checkbox" data-f="verify_ssl"' + (m.verify_ssl !== false ? ' checked' : '') + '> SSL</label></div>' +
                '<div class="col-md-1 text-right"><button type="button" class="btn btn-danger btn-xs rm-row">&times;</button></div>' +
            '</div>';
        row.querySelector('.rm-row').addEventListener('click', function () { row.remove(); });
        mcpBox.appendChild(row);
    }

    function addRunbookRow(r) {
        r = r || {};
        const row = document.createElement('div');
        row.className = 'runbook-row';
        row.style.cssText = 'padding:8px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;';
        row.innerHTML =
            '<div class="row">' +
                '<div class="col-md-2"><input type="text" class="form-control input-sm" data-f="command" placeholder="/mycmd" value="' + escAttr(r.command) + '"></div>' +
                '<div class="col-md-3"><input type="text" class="form-control input-sm" data-f="label" placeholder="Short label" value="' + escAttr(r.label) + '"></div>' +
                '<div class="col-md-6"><input type="text" class="form-control input-sm" data-f="prompt" placeholder="Prompt template sent to AI" value="' + escAttr(r.prompt) + '"></div>' +
                '<div class="col-md-1 text-right"><button type="button" class="btn btn-danger btn-xs rm-row">&times;</button></div>' +
            '</div>';
        row.querySelector('.rm-row').addEventListener('click', function () { row.remove(); });
        runbooksBox.appendChild(row);
    }

    initialProfiles.forEach(addProfileRow);
    initialExtraMcp.forEach(addMcpRow);
    initialRunbooks.forEach(addRunbookRow);

    document.getElementById('btn-add-profile').addEventListener('click', function () { addProfileRow({}); });
    document.getElementById('btn-add-mcp').addEventListener('click', function () { addMcpRow({ verify_ssl: true }); });
    document.getElementById('btn-add-runbook').addEventListener('click', function () { addRunbookRow({}); });

    document.getElementById('ai-settings-form').addEventListener('submit', function () {
        const profiles = [];
        profilesBox.querySelectorAll('.profile-row').forEach(function (r) {
            const model = r.querySelector('[data-f="model"]').value.trim();
            if (!model) return;
            profiles.push({
                id: r.querySelector('[data-f="id"]').value.trim(),
                label: r.querySelector('[data-f="label"]').value.trim(),
                model: model,
                provider: r.querySelector('[data-f="provider"]').value,
                base_url: r.querySelector('[data-f="base_url"]').value.trim(),
                api_key: r.querySelector('[data-f="api_key"]').value.trim()
            });
        });
        document.getElementById('model_profiles_json').value = JSON.stringify(profiles);

        const mcps = [];
        mcpBox.querySelectorAll('.mcp-row').forEach(function (r) {
            const name = r.querySelector('[data-f="name"]').value.trim();
            const url = r.querySelector('[data-f="url"]').value.trim();
            if (!name || !url) return;
            mcps.push({
                name: name,
                url: url,
                bearer_token: r.querySelector('[data-f="bearer_token"]').value.trim(),
                verify_ssl: r.querySelector('[data-f="verify_ssl"]').checked
            });
        });
        document.getElementById('extra_mcp_servers_json').value = JSON.stringify(mcps);

        const rbs = [];
        runbooksBox.querySelectorAll('.runbook-row').forEach(function (r) {
            const cmd = r.querySelector('[data-f="command"]').value.trim();
            const prompt = r.querySelector('[data-f="prompt"]').value.trim();
            if (!cmd || !prompt) return;
            rbs.push({
                command: cmd,
                label: r.querySelector('[data-f="label"]').value.trim(),
                prompt: prompt
            });
        });
        document.getElementById('custom_runbooks_json').value = JSON.stringify(rbs);
    });

    const settingsKbAddBtn = document.getElementById('settings-kb-add-btn');
    if (settingsKbAddBtn) {
        settingsKbAddBtn.addEventListener('click', async function () {
            const inp = document.getElementById('settings-kb-new-rule');
            const txt = (inp.value || '').trim();
            if (!txt) return;
            const res = await fetch(@json(route('ai_plugin.knowledge.rule.save')), {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ text: txt, scope: 'global', source: 'manual' })
            });
            if (res.ok) window.location.reload();
        });
    }

    document.querySelectorAll('.kb-del-rule').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id) return;
            const res = await fetch(@json(url('/plugin/ai/knowledge/rule')) + '/' + encodeURIComponent(id) + '?scope=global', {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
            });
            if (res.ok) btn.closest('li').remove();
        });
    });

    document.querySelectorAll('.kb-del-pattern').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id) return;
            const res = await fetch(@json(url('/plugin/ai/knowledge/pattern')) + '/' + encodeURIComponent(id) + '?scope=global', {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
            });
            if (res.ok) btn.closest('li').remove();
        });
    });

    document.querySelectorAll('.man-del-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id) return;
            const res = await fetch(@json(url('/plugin/ai/settings/manuals')) + '/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
            });
            if (res.ok) btn.closest('tr').remove();
        });
    });

    const testWebBtn = document.getElementById('btn-test-web-search');
    if (testWebBtn) {
        testWebBtn.addEventListener('click', async function () {
            const out = document.getElementById('web-search-test-result');
            out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Testing web search...';
            try {
                const { ok, data } = await postJson(@json(route('ai_plugin.settings.test_web_search')), {
                    web_search_provider: document.getElementById('web_search_provider').value,
                    web_search_searxng_url: document.getElementById('web_search_searxng_url').value,
                    web_search_api_key: document.getElementById('web_search_api_key').value,
                    web_proxy_url: document.getElementById('web_proxy_url').value
                });
                if (ok && data.ok) {
                    const px = data.proxy_used ? ' via proxy' : '';
                    const sample = data.first_title ? ' — e.g. "' + escAttr(data.first_title.slice(0, 60)) + '"' : '';
                    out.innerHTML = '<span class="text-success"><strong>Connected!</strong> ' + escAttr(data.provider) + px + ' returned ' + (data.count || 0) + ' results (' + (data.duration_ms || 0) + 'ms)' + sample + '</span>';
                } else {
                    out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + escAttr(data.error || 'Unknown error') + '</span>';
                }
            } catch (e) {
                out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + escAttr(e.message) + '</span>';
            }
        });
    }

    const testDigestBtn = document.getElementById('btn-test-digest');
    if (testDigestBtn) {
        testDigestBtn.addEventListener('click', async function () {
            const out = document.getElementById('digest-test-result');
            out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Sending test webhook...';
            try {
                const { ok, data } = await postJson(@json(route('ai_plugin.settings.digest.test')), {
                    digest_webhook_url: document.getElementById('digest_webhook_url').value,
                    digest_webhook_channel: document.getElementById('digest_webhook_channel').value,
                    digest_telegram_chat_id: document.getElementById('digest_telegram_chat_id').value
                });
                if (ok && data.ok) {
                    out.innerHTML = '<span class="text-success"><strong>Sent!</strong> Webhook returned HTTP ' + (data.http_code || 200) + '.</span>';
                } else {
                    out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + escAttr(data.error || 'Unknown error') + '</span>';
                }
            } catch (e) {
                out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + escAttr(e.message) + '</span>';
            }
        });
    }

    const runDigestBtn = document.getElementById('btn-run-digest-now');
    if (runDigestBtn) {
        runDigestBtn.addEventListener('click', async function () {
            const out = document.getElementById('digest-test-result');
            const prev = document.getElementById('digest-run-preview');
            runDigestBtn.disabled = true;
            out.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Generating 24h NOC Digest (may take 15-45s)...';
            if (prev) prev.style.display = 'none';
            try {
                const { ok, data } = await postJson(@json(route('ai_plugin.settings.digest.run')), {
                    hours: 24,
                    digest_webhook_url: document.getElementById('digest_webhook_url').value,
                    digest_webhook_channel: document.getElementById('digest_webhook_channel').value,
                    digest_telegram_chat_id: document.getElementById('digest_telegram_chat_id').value
                });
                if (ok && data.ok) {
                    const deliveryMsg = data.delivered ? ' & delivered to webhook (HTTP ' + (data.http_code || 200) + ')' : ' (preview only — no webhook URL set)';
                    out.innerHTML = '<span class="text-success"><strong>Digest complete</strong> (' + (data.tools_count || 0) + ' tools)' + deliveryMsg + '.</span>';
                    if (prev && data.markdown) {
                        prev.textContent = data.markdown;
                        prev.style.display = 'block';
                    }
                } else {
                    out.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + escAttr(data.error || 'Unknown error') + '</span>';
                }
            } catch (e) {
                out.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + escAttr(e.message) + '</span>';
            } finally {
                runDigestBtn.disabled = false;
            }
        });
    }

    const searchManBtn = document.getElementById('btn-search-manuals');
    if (searchManBtn) {
        searchManBtn.addEventListener('click', async function () {
            const q = (document.getElementById('man-search-q').value || '').trim();
            const vendor = (document.getElementById('man-search-vendor').value || '').trim();
            const out = document.getElementById('man-search-results');
            if (!q) return;
            out.innerHTML = '<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Searching...</span>';
            try {
                const { ok, data } = await postJson(@json(route('ai_plugin.settings.manuals.search')), { query: q, vendor: vendor });
                if (!ok || !data.ok) {
                    out.innerHTML = '<span class="text-danger">' + escAttr(data.error || 'Search failed') + '</span>';
                    return;
                }
                const hits = data.hits || [];
                if (!hits.length) {
                    out.innerHTML = '<span class="text-muted">No matches found (backend: <code>' + escAttr(data.backend || '') + '</code>).</span>';
                    return;
                }
                out.innerHTML = '<div class="text-muted" style="margin-bottom:6px;font-size:11px;">Found ' + hits.length + ' excerpts (backend: <code>' + escAttr(data.backend || '') + '</code>)</div>' +
                    hits.map(function (h) {
                        return '<div style="padding:6px 8px;border:1px solid rgba(128,128,128,0.2);border-radius:4px;margin-bottom:6px;">' +
                            '<strong>' + escAttr(h.filename) + '</strong> <span class="label label-info">' + escAttr(h.vendor) + '</span> <span class="label label-default">p.' + escAttr(h.page_num) + '</span>' +
                            '<div style="margin-top:4px;white-space:pre-wrap;font-size:11px;opacity:0.9;">' + escAttr(String(h.excerpt || '').slice(0, 400)) + '</div>' +
                            '</div>';
                    }).join('');
            } catch (e) {
                out.innerHTML = '<span class="text-danger">' + escAttr(e.message) + '</span>';
            }
        });
    }
    const SKILLS_BASE_URL = @json(route('ai_plugin.settings.skills.save'));
    const restoreSkillsBtn = document.getElementById('btn-restore-skills');
    if (restoreSkillsBtn) {
        restoreSkillsBtn.addEventListener('click', async function () {
            if (!confirm('Restore any missing starter NOC Skills? Existing edits and custom skills will be kept.')) return;
            const { ok } = await postJson(@json(route('ai_plugin.settings.skills.restore')), {});
            if (ok) window.location.reload();
        });
    }
    document.querySelectorAll('.skill-toggle-cb').forEach(function (cb) {
        cb.addEventListener('change', async function () {
            const id = cb.getAttribute('data-id');
            try {
                await postJson(SKILLS_BASE_URL + '/' + encodeURIComponent(id) + '/toggle', { enabled: cb.checked });
            } catch (e) {
                cb.checked = !cb.checked;
            }
        });
    });
    document.querySelectorAll('.skill-edit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('skill-form-id').value = btn.getAttribute('data-id') || '';
            document.getElementById('skill-form-name').value = btn.getAttribute('data-name') || '';
            document.getElementById('skill-form-desc').value = btn.getAttribute('data-desc') || '';
            document.getElementById('skill-form-triggers').value = btn.getAttribute('data-triggers') || '';
            document.getElementById('skill-form-instructions').value = btn.getAttribute('data-instructions') || '';
            document.getElementById('skill-form-name').focus();
        });
    });
    document.querySelectorAll('.skill-del-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id || !confirm('Delete custom skill "' + id + '"?')) return;
            const res = await fetch(SKILLS_BASE_URL + '/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            });
            if (res.ok) window.location.reload();
        });
    });
    const resetSkillBtn = document.getElementById('btn-reset-skill');
    if (resetSkillBtn) {
        resetSkillBtn.addEventListener('click', function () {
            document.getElementById('skill-form-id').value = '';
            document.getElementById('skill-form-name').value = '';
            document.getElementById('skill-form-desc').value = '';
            document.getElementById('skill-form-triggers').value = '';
            document.getElementById('skill-form-instructions').value = '';
            document.getElementById('skill-form-status').textContent = '';
        });
    }
    const saveSkillBtn = document.getElementById('btn-save-skill');
    if (saveSkillBtn) {
        saveSkillBtn.addEventListener('click', async function () {
            const st = document.getElementById('skill-form-status');
            const name = (document.getElementById('skill-form-name').value || '').trim();
            const instructions = (document.getElementById('skill-form-instructions').value || '').trim();
            if (!name || instructions.length < 10) {
                st.innerHTML = '<span class="text-danger">Name and SOP instructions (min 10 chars) are required.</span>';
                return;
            }
            st.innerHTML = '<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Saving…</span>';
            try {
                const { ok, data } = await postJson(SKILLS_BASE_URL, {
                    id: (document.getElementById('skill-form-id').value || '').trim(),
                    name: name,
                    description: (document.getElementById('skill-form-desc').value || '').trim(),
                    triggers: (document.getElementById('skill-form-triggers').value || '').trim(),
                    instructions: instructions,
                    enabled: true
                });
                if (ok && data.ok) {
                    window.location.reload();
                } else {
                    st.innerHTML = '<span class="text-danger">' + escAttr(data.message || data.error || 'Failed to save skill') + '</span>';
                }
            } catch (e) {
                st.innerHTML = '<span class="text-danger">' + escAttr(e.message) + '</span>';
            }
        });
    }

    const PERSONAS_BASE_URL = @json(route('ai_plugin.settings.personas.save'));
    const restorePersonasBtn = document.getElementById('btn-restore-personas');
    if (restorePersonasBtn) {
        restorePersonasBtn.addEventListener('click', async function () {
            if (!confirm('Restore any missing starter AI Personas? Existing edits and custom personas will be kept.')) return;
            const { ok } = await postJson(@json(route('ai_plugin.settings.personas.restore')), {});
            if (ok) window.location.reload();
        });
    }
    document.querySelectorAll('.persona-edit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('persona-form-id').value = btn.getAttribute('data-id') || '';
            document.getElementById('persona-form-name').value = btn.getAttribute('data-name') || '';
            document.getElementById('persona-form-desc').value = btn.getAttribute('data-desc') || '';
            document.getElementById('persona-form-instructions').value = btn.getAttribute('data-instructions') || '';
            document.getElementById('persona-form-model').value = btn.getAttribute('data-model') || '';
            document.getElementById('persona-form-name').focus();
        });
    });
    document.querySelectorAll('.persona-del-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id || !confirm('Delete persona "' + id + '"?')) return;
            const res = await fetch(PERSONAS_BASE_URL + '/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            });
            if (res.ok) window.location.reload();
        });
    });
    const resetPersonaBtn = document.getElementById('btn-reset-persona');
    if (resetPersonaBtn) {
        resetPersonaBtn.addEventListener('click', function () {
            document.getElementById('persona-form-id').value = '';
            document.getElementById('persona-form-name').value = '';
            document.getElementById('persona-form-desc').value = '';
            document.getElementById('persona-form-instructions').value = '';
            document.getElementById('persona-form-model').value = '';
            document.getElementById('persona-form-status').textContent = '';
        });
    }
    const savePersonaBtn = document.getElementById('btn-save-persona');
    if (savePersonaBtn) {
        savePersonaBtn.addEventListener('click', async function () {
            const st = document.getElementById('persona-form-status');
            const name = (document.getElementById('persona-form-name').value || '').trim();
            if (name.length < 2) {
                st.innerHTML = '<span class="text-danger">Display Name (min 2 chars) is required.</span>';
                return;
            }
            st.innerHTML = '<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Saving…</span>';
            try {
                const { ok, data } = await postJson(PERSONAS_BASE_URL, {
                    id: (document.getElementById('persona-form-id').value || '').trim(),
                    name: name,
                    description: (document.getElementById('persona-form-desc').value || '').trim(),
                    instructions: (document.getElementById('persona-form-instructions').value || '').trim(),
                    model_profile: (document.getElementById('persona-form-model').value || '').trim()
                });
                if (ok && data.ok) {
                    window.location.reload();
                } else {
                    st.innerHTML = '<span class="text-danger">' + escAttr(data.message || data.error || 'Failed to save persona') + '</span>';
                }
            } catch (e) {
                st.innerHTML = '<span class="text-danger">' + escAttr(e.message) + '</span>';
            }
        });
    }

    const SCHED_BASE_URL = @json(route('ai_plugin.settings.schedules.save'));
    document.querySelectorAll('.sched-toggle-cb').forEach(function (cb) {
        cb.addEventListener('change', async function () {
            const id = cb.getAttribute('data-id');
            try {
                await postJson(SCHED_BASE_URL + '/' + encodeURIComponent(id) + '/toggle', { enabled: cb.checked });
            } catch (e) { cb.checked = !cb.checked; }
        });
    });
    document.querySelectorAll('.sched-edit-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            document.getElementById('sched-form-id').value = btn.getAttribute('data-id') || '';
            document.getElementById('sched-form-name').value = btn.getAttribute('data-name') || '';
            document.getElementById('sched-form-cron').value = btn.getAttribute('data-cron') || '0 8 * * 1';
            document.getElementById('sched-form-prompt').value = btn.getAttribute('data-prompt') || '';
            document.getElementById('sched-form-webhook').checked = btn.getAttribute('data-webhook') === '1';
            document.getElementById('sched-form-name').focus();
        });
    });
    document.querySelectorAll('.sched-del-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            if (!id || !confirm('Delete scheduled AI automation "' + id + '"?')) return;
            const res = await fetch(SCHED_BASE_URL + '/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
            });
            if (res.ok) window.location.reload();
        });
    });
    document.querySelectorAll('.sched-run-btn').forEach(function (btn) {
        btn.addEventListener('click', async function () {
            const id = btn.getAttribute('data-id');
            const orig = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Running…';
            try {
                const { ok, data } = await postJson(SCHED_BASE_URL + '/' + encodeURIComponent(id) + '/run', {});
                alert(ok && data.ok ? ('Completed (' + (data.status || 'ok') + '):\n\n' + (data.preview || '')) : ('Failed: ' + (data.error || 'Unknown error')));
                if (ok && data.ok) window.location.reload();
            } catch (e) {
                alert('Error: ' + e.message);
            } finally {
                btn.disabled = false;
                btn.innerHTML = orig;
            }
        });
    });
    const resetSchedBtn = document.getElementById('btn-reset-sched');
    if (resetSchedBtn) {
        resetSchedBtn.addEventListener('click', function () {
            document.getElementById('sched-form-id').value = '';
            document.getElementById('sched-form-name').value = '';
            document.getElementById('sched-form-cron').value = '0 8 * * 1';
            document.getElementById('sched-form-prompt').value = '';
            document.getElementById('sched-form-webhook').checked = true;
            document.getElementById('sched-form-status').textContent = '';
        });
    }
    const saveSchedBtn = document.getElementById('btn-save-sched');
    if (saveSchedBtn) {
        saveSchedBtn.addEventListener('click', async function () {
            const st = document.getElementById('sched-form-status');
            const name = (document.getElementById('sched-form-name').value || '').trim();
            const cron = (document.getElementById('sched-form-cron').value || '').trim();
            const prompt = (document.getElementById('sched-form-prompt').value || '').trim();
            if (!name || !cron || prompt.length < 5) {
                st.innerHTML = '<span class="text-danger">Job name, 5-field cron, and prompt are required.</span>';
                return;
            }
            st.innerHTML = '<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Saving…</span>';
            try {
                const { ok, data } = await postJson(SCHED_BASE_URL, {
                    id: (document.getElementById('sched-form-id').value || '').trim(),
                    name: name,
                    cron: cron,
                    prompt: prompt,
                    send_webhook: document.getElementById('sched-form-webhook').checked,
                    enabled: true
                });
                if (ok && data.ok) {
                    window.location.reload();
                } else {
                    st.innerHTML = '<span class="text-danger">' + escAttr(data.error || data.message || 'Failed to save schedule') + '</span>';
                }
            } catch (e) {
                st.innerHTML = '<span class="text-danger">' + escAttr(e.message) + '</span>';
            }
        });
    }
})();
</script>
@endsection
