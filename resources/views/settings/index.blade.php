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

    <form method="POST" action="{{ route('ai_plugin.settings.save') }}" id="ai-settings-form">
        @csrf

        {{-- 1. MCP Server Settings --}}
        <div class="panel panel-default">
            <div class="panel-heading">
                <strong>1. LibreNMS-MCP Server (Streamable HTTP)</strong>
            </div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-md-8">
                        <div class="form-group">
                            <label for="mcp_url">MCP Endpoint URL</label>
                            <input type="url" class="form-control" id="mcp_url" name="mcp_url"
                                   placeholder="http://192.168.4.146:8220/mcp"
                                   value="{{ old('mcp_url', $settings['mcp_url']) }}" required>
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
                    <div class="col-md-4">
                        <div class="form-group">
                            <label for="llm_timeout">LLM Timeout (seconds)</label>
                            <input type="number" class="form-control" id="llm_timeout" name="llm_timeout"
                                   min="10" max="300" value="{{ old('llm_timeout', $settings['llm_timeout']) }}">
                        </div>
                    </div>
                    <div class="col-md-8" style="padding-top: 26px;">
                        <label style="font-weight: normal;">
                            <input type="checkbox" id="llm_verify_ssl" name="llm_verify_ssl" value="1"
                                   @checked(old('llm_verify_ssl', $settings['llm_verify_ssl']))>
                            Verify SSL certificate for LLM API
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
                        <strong>Auto-discover &amp; query installed LibreNMS plugins (read-only)</strong> — lets AI read Graylog, Nautobot, Akvorado Flow, and Semaphore directly using each plugin's existing configuration.
                    </label>
                </div>

                @if(!empty($pluginDiscovery['bridges']))
                    <div style="margin: 10px 0 14px; padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; font-size: 12px;">
                        <div style="font-weight: 700; margin-bottom: 6px;">Discovered Plugin Bridges:</div>
                        @foreach($pluginDiscovery['bridges'] as $slug => $bridge)
                            <div style="display:flex; align-items:center; justify-content:space-between; padding: 4px 0; border-bottom: 1px solid rgba(128,128,128,0.12);">
                                <div>
                                    <strong>{{ $bridge['label'] }}</strong>
                                    <span class="text-muted"> — {{ $bridge['description'] }}</span>
                                </div>
                                @if($bridge['enabled'])
                                    <span class="label label-success">Connected ({{ count($bridge['tools']) }} tools)</span>
                                @else
                                    <span class="label label-default">Not installed / disabled</span>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif

                <div class="checkbox">
                    <label>
                        <input type="checkbox" name="navbar_button" value="1"
                               @checked(old('navbar_button', $settings['navbar_button']))>
                        Show top-bar <strong>AI</strong> icon &amp; slide-over drawer next to <strong>Alerts</strong>
                    </label>
                </div>

                <div class="form-group" style="margin-top: 10px;">
                    <label for="system_prompt">System Prompt</label>
                    <textarea class="form-control" id="system_prompt" name="system_prompt" rows="6">{{ old('system_prompt', $settings['system_prompt']) }}</textarea>
                </div>
            </div>
        </div>

        <button type="submit" class="btn btn-primary">
            <i class="fa fa-save"></i> Save Settings
        </button>
    </form>
</div>

<script>
(function () {
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());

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
})();
</script>
@endsection
