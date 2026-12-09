@extends('layouts.librenmsv1')

@section('title', 'LibreNMS AI')

@section('content')
<div class="container-fluid" style="padding: 15px 20px 30px;">
    <div class="row" style="margin-bottom: 14px;">
        <div class="col-md-6">
            <h3 style="margin: 0; display:flex; align-items:center; gap:10px;">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:linear-gradient(135deg,#6366f1,#06b6d4);color:#fff;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8L12 2z"/>
                    </svg>
                </span>
                <span>LibreNMS AI</span>
                @if(!empty($canWrite))
                    <span class="label label-warning" style="font-size:11px;" title="Admin Read-Write mode enabled (logged to Eventlog)">Read-Write</span>
                @else
                    <span class="label label-info" style="font-size:11px;">Read-Only</span>
                @endif
                @if($llmModel !== '')
                    <span class="label label-default" style="font-size:11px;">{{ $llmModel }}</span>
                @endif
                <span id="ai-my-tokens-badge" class="label label-default" style="font-size:11px;" title="Total tokens used by your account">
                    {{ number_format((int) ($myUsage['total_tokens'] ?? 0)) }} tokens
                </span>
            </h3>
        </div>
        <div class="col-md-6 text-right">
            <a href="{{ route('ai_plugin.health_dashboard') }}" class="btn btn-default btn-sm" title="Open Proactive Network Health Dashboard (optics, drift, loops, NAC, aging HW & incidents)">
                <i class="fa fa-heartbeat text-danger"></i> Proactive Health
            </a>
            @if(!empty($features['export'] ?? true))
                <button type="button" id="ai-report-btn" class="btn btn-success btn-sm" title="Generate a structured NOC Findings Report from this chat" @if(!$isConfigured) disabled @endif>
                    <i class="fa fa-file-text-o"></i> Findings Report
                </button>
                <div class="btn-group">
                    <button type="button" class="btn btn-default btn-sm dropdown-toggle" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false">
                        <i class="fa fa-download"></i> Export <span class="caret"></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-right">
                        <li><a href="#" id="ai-export-pdf-btn"><i class="fa fa-file-pdf-o fa-fw"></i> Export Chat as PDF / Print</a></li>
                        <li><a href="#" id="ai-export-btn"><i class="fa fa-file-code-o fa-fw"></i> Export Chat as Markdown (.md)</a></li>
                    </ul>
                </div>
            @endif
            <button type="button" id="ai-auto-feed-btn" class="btn btn-default btn-sm" data-toggle="modal" data-target="#ai-auto-feed-modal" title="View Autonomous Investigations (ai:watch &amp; ai:digest)">
                <i class="fa fa-bolt"></i> Auto Feed
                @if(($autonomousFeedCount ?? 0) > 0)
                    <span class="badge">{{ $autonomousFeedCount }}</span>
                @endif
            </button>
            <button type="button" id="ai-kb-btn" class="btn btn-default btn-sm" data-toggle="modal" data-target="#ai-kb-modal" title="View, search, add, or remove AI Memories &amp; Saved Patterns">
                <i class="fa fa-lightbulb-o"></i> Memories
            </button>
            <button type="button" id="ai-prefs-btn" class="btn btn-default btn-sm" data-toggle="modal" data-target="#ai-prefs-modal" title="My Personal AI Preferences">
                <i class="fa fa-sliders"></i> My Prefs
            </button>
            <button type="button" id="ai-minimize-btn" class="btn btn-default btn-sm" title="Switch back to slide-over drawer">
                <i class="fa fa-compress"></i> Drawer ↙
            </button>
            <button type="button" id="ai-new-btn" class="btn btn-default btn-sm">
                <i class="fa fa-plus"></i> New Chat
            </button>
            @if($isAdmin)
                <a href="{{ route('ai_plugin.settings') }}" class="btn btn-primary btn-sm">
                    <i class="fa fa-cog"></i> Settings
                </a>
            @endif
        </div>
    </div>

    @if(!$isConfigured)
        <div class="alert alert-warning">
            <strong>Setup required:</strong> LibreNMS AI needs an MCP server URL and an LLM provider/model.
            @if($isAdmin)
                <a href="{{ route('ai_plugin.settings') }}" class="alert-link">Open AI Settings</a> to configure and test your connection.
            @else
                Please ask a LibreNMS administrator to configure the AI plugin.
            @endif
        </div>
    @endif

    <div class="row">
        {{-- Left Sidebar: Private Chat History, Active Alerts & Quick Prompts --}}
        <div class="col-md-4 col-lg-3">
            @if(!empty($features['history'] ?? true))
            <div class="panel panel-default">
                <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                    <strong><i class="fa fa-history"></i> My Chat History</strong>
                    <span class="label label-default" style="font-size:10px;" title="Visible only to your LibreNMS account">Private</span>
                </div>
                <div style="padding: 6px 6px 2px;">
                    <input type="search" id="ai-history-search" class="form-control input-sm" placeholder="Search my chats (IP, host, alert)..." autocomplete="off">
                </div>
                <div id="ai-history-list" class="panel-body" style="padding: 6px; max-height: 210px; overflow-y: auto; font-size: 12px;">
                    @if(count($conversations) === 0)
                        <p class="text-muted" style="margin: 6px;">No saved chats yet.</p>
                    @endif
                </div>
            </div>
            @endif

            <div class="panel panel-default">
                <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                    <strong><i class="fa fa-exclamation-triangle text-danger"></i> Active Alerts ({{ count($activeAlerts) }})</strong>
                    @if(count($activeAlerts) > 0 && $isConfigured)
                        <button type="button" id="ai-correlate-btn" class="btn btn-xs btn-warning" title="Group active alerts by upstream root cause">
                            <i class="fa fa-sitemap"></i> Correlate
                        </button>
                    @endif
                </div>
                <div class="panel-body" style="padding: 8px; max-height: 240px; overflow-y: auto;">
                    @if(count($activeAlerts) === 0)
                        <p class="text-muted" style="margin: 8px; font-size: 12px;">No active alerts found for your devices.</p>
                    @else
                        @foreach($activeAlerts as $alert)
                            <div style="padding: 8px; border-bottom: 1px solid rgba(128,128,128,0.2); font-size: 12px;">
                                <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:6px;">
                                    <div>
                                        <strong>{{ $alert['hostname'] }}</strong>
                                        <div class="text-muted" style="font-size:11px;">{{ $alert['rule_name'] }}</div>
                                    </div>
                                    <button type="button"
                                            class="btn btn-xs btn-info ai-analyze-alert-btn"
                                            data-alert-id="{{ $alert['id'] }}"
                                            data-device-id="{{ $alert['device_id'] }}"
                                            data-hostname="{{ $alert['hostname'] }}"
                                            data-rule="{{ $alert['rule_name'] }}">
                                        Analyze
                                    </button>
                                </div>
                            </div>
                        @endforeach
                    @endif
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                    <strong><i class="fa fa-paperclip"></i> My Manuals &amp; Files</strong>
                    <button type="button" id="ai-sidebar-upload-btn" class="btn btn-default btn-xs" title="Upload PDF manual, config, or log"><i class="fa fa-upload"></i> Upload</button>
                </div>
                <div id="ai-docs-list" class="panel-body" style="padding: 6px; max-height: 170px; overflow-y: auto; font-size: 12px;">
                    @if(count($attachments ?? []) === 0)
                        <p class="text-muted" style="margin: 6px;">Upload vendor PDF manuals, configs, or logs to reference during troubleshooting.</p>
                    @endif
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading">
                    <strong><i class="fa fa-bolt"></i> Quick Prompts</strong>
                </div>
                <div class="list-group" style="font-size: 12px;">
                    <a href="#" class="list-group-item ai-quick-prompt" data-prompt="Summarize all active alerts right now, grouped by severity and probable impact.">
                        Summarize active alerts by impact
                    </a>
                    <a href="#" class="list-group-item ai-quick-prompt" data-prompt="Check recent device outages and list any devices currently down or flapping.">
                        Recent outages &amp; down devices
                    </a>
                    <a href="#" class="list-group-item ai-quick-prompt" data-prompt="List devices backed up in Oxidized and check if any devices have backup issues.">
                        Check Oxidized config backup status
                    </a>
                    <a href="#" class="list-group-item ai-quick-prompt" data-prompt="Check BGP and OSPF sessions across the network and highlight any non-established peers.">
                        Audit BGP / OSPF neighbor states
                    </a>
                    <a href="#" class="list-group-item ai-quick-prompt" data-prompt="Show the latest critical eventlogs and syslogs across the network.">
                        Latest critical eventlogs &amp; syslogs
                    </a>
                </div>
            </div>
        </div>

        {{-- Main Chat Workspace --}}
        <div class="col-md-8 col-lg-9">
            <div class="panel panel-default" style="display:flex; flex-direction:column; height: 76vh; min-height: 520px; overflow:hidden;">
                <div id="ai-chat-messages" style="flex:1; min-height:0; overflow-y:auto; padding:16px; display:flex; flex-direction:column; gap:12px;"></div>
                <div class="panel-footer" style="flex-shrink:0;position:relative;">
                    <div id="ai-slash-menu" style="display:none;position:absolute;left:12px;right:12px;bottom:100%;margin-bottom:4px;z-index:50;background:#fff;border:1px solid #d1d5db;border-radius:6px;box-shadow:0 -4px 16px rgba(0,0,0,0.14);max-height:220px;overflow-y:auto;font-size:12px;"></div>
                    <div id="ai-mode-bar" style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;justify-content:space-between;margin-bottom:8px;font-size:12px;">
                        <div class="btn-group btn-group-xs" role="group" aria-label="Investigation Mode">
                            <button type="button" class="btn btn-default ai-mode-btn" data-mode="quick" title="Fast inventory questions and lookups (3 steps)"><i class="fa fa-bolt"></i> Quick Ask</button>
                            <button type="button" class="btn btn-primary ai-mode-btn" data-mode="investigate" title="Multi-system troubleshooting and evidence collection (8 steps)"><i class="fa fa-search"></i> Investigate</button>
                            <button type="button" class="btn btn-default ai-mode-btn" data-mode="deep" title="Complex incidents, multi-hop correlation &amp; historical analysis (12 steps)"><i class="fa fa-sitemap"></i> Deep Analysis</button>
                        </div>
                        <button type="button" id="ai-compare-btn" class="btn btn-default btn-xs" title="Compare two devices or ports side by side"><i class="fa fa-columns"></i> Compare 2 Devices/Ports</button>
                    </div>
                    <div id="ai-attached-chips" style="display:none;flex-wrap:wrap;gap:6px;margin-bottom:8px;"></div>
                    <input type="file" id="ai-file-input" style="display:none;" accept=".pdf,.txt,.log,.cfg,.conf,.md,.csv,.json,.yaml,.yml,.xml,.png,.jpg,.jpeg,.webp">
                    <form id="ai-chat-form" style="display:flex;gap:8px;align-items:center;">
                        <button type="button" id="ai-attach-btn" class="btn btn-default" title="Attach PDF manual, config, log, or image (max 15 MB)" @if(!$isConfigured) disabled @endif>
                            <i class="fa fa-paperclip"></i>
                        </button>
                        @if(count($personas ?? []) > 1)
                            <select id="ai-persona-select" class="form-control" style="width:auto;max-width:175px;flex-shrink:0;" title="Select AI Agent Persona">
                                @foreach($personas as $per)
                                    <option value="{{ $per['id'] }}" title="{{ $per['description'] ?? '' }}">{{ $per['name'] }}</option>
                                @endforeach
                            </select>
                        @endif
                        @if(count($modelChoices ?? []) > 1)
                            <select id="ai-model-select" class="form-control" style="width:auto;max-width:190px;flex-shrink:0;" title="Select LLM Model">
                                @foreach($modelChoices as $mc)
                                    <option value="{{ $mc['id'] }}">{{ $mc['label'] }}</option>
                                @endforeach
                            </select>
                        @endif
                        <input type="text"
                               id="ai-chat-input"
                               class="form-control"
                               placeholder="Ask anything or type / for NOC runbooks (/morning, /handover, /correlate, /audit, /trace, /rule)..."
                               value="{{ $initialPrompt }}"
                               autocomplete="off"
                               @if(!$isConfigured) disabled @endif>
                        <button type="submit" id="ai-chat-submit" class="btn btn-primary" @if(!$isConfigured) disabled @endif>
                            <i class="fa fa-paper-plane"></i> Ask
                        </button>
                        <button type="button" id="ai-chat-cancel" class="btn btn-danger" style="display:none;" title="Cancel active investigation">
                            <i class="fa fa-stop"></i> Cancel
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Per-User Private Preferences Modal --}}
<div class="modal fade" id="ai-prefs-modal" tabindex="-1" role="dialog" aria-labelledby="aiPrefsTitle">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="aiPrefsTitle"><i class="fa fa-sliders"></i> My AI Preferences (Private)</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="pref-model">Preferred Default Model</label>
                    <select class="form-control" id="pref-model">
                        @foreach(($modelChoices ?? []) as $mc)
                            <option value="{{ $mc['id'] }}" @selected(($userPrefs['default_model_profile'] ?? 'default') === $mc['id'])>{{ $mc['label'] }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="pref-style">Response Style</label>
                    <select class="form-control" id="pref-style">
                        <option value="concise" @selected(($userPrefs['response_style'] ?? 'balanced') === 'concise')>Concise (short NOC bullets &amp; key metrics)</option>
                        <option value="balanced" @selected(($userPrefs['response_style'] ?? 'balanced') === 'balanced')>Balanced (default)</option>
                        <option value="detailed" @selected(($userPrefs['response_style'] ?? 'balanced') === 'detailed')>Detailed (deep technical reasoning &amp; CLI commands)</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="pref-tools">Show "Tools Used" Trace</label>
                    <select class="form-control" id="pref-tools">
                        <option value="collapsed" @selected(($userPrefs['tools_display'] ?? 'collapsed') === 'collapsed')>Collapsed (click to expand)</option>
                        <option value="expanded" @selected(($userPrefs['tools_display'] ?? 'collapsed') === 'expanded')>Expanded by default</option>
                        <option value="hidden" @selected(($userPrefs['tools_display'] ?? 'collapsed') === 'hidden')>Hidden</option>
                    </select>
                </div>
                <div class="checkbox" style="margin-bottom:12px;">
                    <label>
                        <input type="checkbox" id="pref-memories" @checked($userPrefs['enable_memories'] ?? true)>
                        <strong>Enable AI Memories</strong> (allow LibreNMS AI to recall &amp; auto-save memories when you say "Remember that…")
                    </label>
                </div>
                <div class="form-group">
                    <label for="pref-rules">My Personal Filtering Notes &amp; Hints</label>
                    <textarea class="form-control" id="pref-rules" rows="4" placeholder="Examples:&#10;- I manage the Berlin &amp; London sites.&#10;- Always show VLAN and Oxidized status when I ask about switches.">{{ $userPrefs['personal_rules'] ?? '' }}</textarea>
                    <p class="help-block">Saved privately for your account only and applied to all your AI chats.</p>
                </div>
                <div id="pref-status" style="font-size:12px;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
                <button type="button" id="pref-save-btn" class="btn btn-primary"><i class="fa fa-save"></i> Save Preferences</button>
            </div>
        </div>
    </div>
</div>

{{-- Knowledge & Remembered Rules Manager Modal --}}
<div class="modal fade" id="ai-kb-modal" tabindex="-1" role="dialog" aria-labelledby="aiKbTitle">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="aiKbTitle"><i class="fa fa-lightbulb-o"></i> AI Memories &amp; Saved Query Patterns</h4>
            </div>
            <div class="modal-body">
                <div style="display:flex;gap:6px;margin-bottom:10px;flex-wrap:wrap;">
                    <input type="text" id="kb-new-rule-text" class="form-control input-sm" style="flex:1;min-width:240px;" placeholder="Add a memory (or tell AI in chat: 'Remember that port 1/1/7 on switch0-7 is a telemetry sink')...">
                    <select id="kb-new-rule-scope" class="form-control input-sm" style="width:auto;">
                        <option value="personal">Personal (only me)</option>
                        @if($isAdmin)
                            <option value="global">Global Team (all users)</option>
                        @endif
                    </select>
                    <button type="button" id="kb-add-rule-btn" class="btn btn-primary btn-sm"><i class="fa fa-plus"></i> Add Memory</button>
                </div>
                <div style="margin-bottom:12px;">
                    <input type="search" id="kb-search-input" class="form-control input-sm" placeholder="Filter memories by keyword, hostname, or source (ai_auto / manual)...">
                </div>

                <div class="row">
                    <div class="col-md-6">
                        <h5 style="font-weight:700;margin-top:0;">My Personal Memories</h5>
                        <div id="kb-personal-rules" style="max-height:220px;overflow-y:auto;font-size:12px;"></div>
                    </div>
                    <div class="col-md-6">
                        <h5 style="font-weight:700;margin-top:0;">Global Team Memories</h5>
                        <div id="kb-global-rules" style="max-height:220px;overflow-y:auto;font-size:12px;"></div>
                    </div>
                </div>

                <hr style="margin:12px 0;">
                <h5 style="font-weight:700;margin-top:0;">Saved Query Patterns (Few-Shot)</h5>
                <div id="kb-patterns-list" style="max-height:180px;overflow-y:auto;font-size:12px;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Autonomous Investigations Inbox Modal --}}
<div class="modal fade" id="ai-auto-feed-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title"><i class="fa fa-bolt"></i> Autonomous Investigations Inbox (<code>ai:watch</code> &amp; <code>ai:digest</code>)</h4>
            </div>
            <div class="modal-body" id="ai-auto-feed-body" style="max-height:65vh;overflow-y:auto;">
                <div class="text-muted">Loading autonomous investigations…</div>
            </div>
            <div class="modal-footer">
                <span class="text-muted pull-left" style="font-size:11px;margin-top:6px;">
                    Schedule via cron: <code>*/5 * * * * cd /opt/librenms &amp;&amp; php artisan ai:watch</code>
                </span>
                <button type="button" class="btn btn-default btn-sm" data-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Create Incident Ticket Modal --}}
<div class="modal fade" id="ai-ticket-modal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal">&times;</button>
                <h4 class="modal-title"><i class="fa fa-ticket"></i> Create Incident Ticket</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="ai-ticket-title">Ticket Summary / Title</label>
                    <input type="text" id="ai-ticket-title" class="form-control input-sm" maxlength="200">
                </div>
                <div class="form-group">
                    <label for="ai-ticket-priority">Priority</label>
                    <select id="ai-ticket-priority" class="form-control input-sm">
                        <option value="Critical">Critical</option>
                        <option value="High">High</option>
                        <option value="Medium" selected>Medium</option>
                        <option value="Low">Low</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="ai-ticket-desc">Description</label>
                    <textarea id="ai-ticket-desc" class="form-control input-sm" rows="7"></textarea>
                </div>
                <div id="ai-ticket-status" style="font-size:12px;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default btn-sm" data-dismiss="modal">Close</button>
                <button type="button" id="ai-ticket-submit" class="btn btn-primary btn-sm"><i class="fa fa-ticket"></i> Create Ticket</button>
            </div>
        </div>
    </div>
</div>

{{-- Remember Rule Modal --}}
<div class="modal fade" id="ai-remember-modal" tabindex="-1" role="dialog" aria-labelledby="aiRememberTitle">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="aiRememberTitle"><i class="fa fa-lightbulb-o"></i> Remember Operational Rule / Fact</h4>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="remember-text">What should LibreNMS AI remember for future queries?</label>
                    <textarea class="form-control" id="remember-text" rows="3" placeholder="e.g. For switch0-7.berlin (10.10.4.247), logs are in Graylog, not LibreNMS syslog."></textarea>
                </div>
                <div class="form-group">
                    <label for="remember-scope">Scope</label>
                    <select class="form-control" id="remember-scope">
                        <option value="personal">Personal (only my chats)</option>
                        @if($isAdmin)
                            <option value="global">Global (all LibreNMS users)</option>
                        @endif
                    </select>
                </div>
                <div id="remember-status" style="font-size:12px;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
                <button type="button" id="remember-save-btn" class="btn btn-primary"><i class="fa fa-check"></i> Save to Knowledge</button>
            </div>
        </div>
    </div>
</div>

@include('ai_plugin::partials.ai-shared-js')
<style>
@keyframes lnmsAiPulse {
    0%, 80%, 100% { opacity: 0.25; transform: scale(0.85); }
    40% { opacity: 1; transform: scale(1.1); }
}
.lnms-ai-dots {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    margin-right: 8px;
    vertical-align: middle;
}
.lnms-ai-dots span {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: linear-gradient(135deg, #6366f1, #06b6d4);
    display: inline-block;
    animation: lnmsAiPulse 1.3s infinite ease-in-out;
}
.lnms-ai-dots span:nth-child(2) { animation-delay: 0.2s; }
.lnms-ai-dots span:nth-child(3) { animation-delay: 0.4s; }
.lnms-ai-md-table-wrap {
    overflow-x: auto;
    margin: 8px 0;
}
.lnms-ai-md-table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12px;
}
.lnms-ai-md-table th,
.lnms-ai-md-table td {
    padding: 6px 9px;
    border: 1px solid rgba(128,128,128,0.28);
    text-align: left;
    vertical-align: top;
}
.lnms-ai-md-table th {
    background: rgba(128,128,128,0.12);
    font-weight: 700;
}
.lnms-ai-code-wrap {
    position: relative;
    margin: 8px 0;
}
.lnms-ai-copy-btn {
    position: absolute;
    top: 6px;
    right: 6px;
    font-size: 11px;
    padding: 2px 7px;
    border-radius: 4px;
    border: 1px solid rgba(128,128,128,0.35);
    background: rgba(255,255,255,0.85);
    color: #1f2937;
    cursor: pointer;
}
.dark .lnms-ai-copy-btn {
    background: rgba(31,41,55,0.9);
    color: #e5e7eb;
}
</style>

<script>
(function () {
    const CHAT_STREAM_URL = @json(route('ai_plugin.chat.stream'));
    const CHAT_URL = @json(route('ai_plugin.chat'));
    const CONVS_URL = @json(route('ai_plugin.conversations.index'));
    const PREFS_URL = @json(route('ai_plugin.preferences.save'));
    const KB_INDEX_URL = @json(route('ai_plugin.knowledge.index'));
    const KB_RULE_URL = @json(route('ai_plugin.knowledge.rule.save'));
    const KB_PATTERN_URL = @json(route('ai_plugin.knowledge.pattern.save'));
    const SHARE_URL = @json(route('ai_plugin.share.create'));
    const FEEDBACK_URL = @json(route('ai_plugin.feedback.submit'));
    const ACTIONS_BASE_URL = @json(url('/plugin/ai/actions'));
    const ATTACHMENTS_URL = @json(route('ai_plugin.attachments.index'));
    const INITIAL_ATTACHMENTS = @json($attachments ?? []);
    const IS_ADMIN = @json((bool) ($isAdmin ?? false));
    const HOME_URL = @json(url('/'));
    const USER_ID = @json((int) ($userId ?? 0));
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    const INITIAL_CONVS = @json($conversations ?? []);
    const RUNBOOKS = @json($runbooks ?? []);
    const DEVICE_LINK_MAP = @json($deviceLinkMap ?? []);
    const DEVICE_BASE_URL = @json(url('/device/device='));
    const FEATURES = @json($features ?? []);
    let USER_PREFS = @json($userPrefs ?? []);
    const INITIAL_CONTEXT = {
        device_id: @json($initialDeviceId),
        alert_id: @json($initialAlertId),
        page_path: '/plugin/ai'
    };

    const ACTIVE_CONV_KEY = 'lnms_ai_active_conv_u' + USER_ID;
    const RETURN_URL_KEY = 'lnms_ai_return_url_u' + USER_ID;
    const AUTO_OPEN_KEY = 'lnms_ai_auto_open_u' + USER_ID;

    const msgsEl = document.getElementById('ai-chat-messages');
    const historyListEl = document.getElementById('ai-history-list');
    const historySearchEl = document.getElementById('ai-history-search');
    const slashMenuEl = document.getElementById('ai-slash-menu');
    const modelSelectEl = document.getElementById('ai-model-select');
    const correlateBtn = document.getElementById('ai-correlate-btn');
    const formEl = document.getElementById('ai-chat-form');
    const fileInputEl = document.getElementById('ai-file-input');
    const attachBtn = document.getElementById('ai-attach-btn');
    const sidebarUploadBtn = document.getElementById('ai-sidebar-upload-btn');
    const attachedChipsEl = document.getElementById('ai-attached-chips');
    const docsListEl = document.getElementById('ai-docs-list');
    let allAttachments = Array.isArray(INITIAL_ATTACHMENTS) ? INITIAL_ATTACHMENTS.slice() : [];
    let activeAttachmentIds = [];
    const inputEl = document.getElementById('ai-chat-input');
    const submitEl = document.getElementById('ai-chat-submit');
    const newBtn = document.getElementById('ai-new-btn');
    const minimizeBtn = document.getElementById('ai-minimize-btn');
    const exportBtn = document.getElementById('ai-export-btn');
    const exportPdfBtn = document.getElementById('ai-export-pdf-btn');
    const reportBtn = document.getElementById('ai-report-btn');

    let activeConvId = null;
    try { activeConvId = localStorage.getItem(ACTIVE_CONV_KEY) || null; } catch (e) {}
    let currentMessages = [];
    let busy = false;

    function esc(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function inlineFormat(s) {
        let out = esc(s);
        out = out.replace(/\[([^\]]+)\]\(((?:\/|https?:\/\/)[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;">$1</a>');
        out = out.replace(/`([^`]+)`/g, function (_, code) {
            const devId = DEVICE_LINK_MAP[code];
            if (devId) {
                return '<a href="' + DEVICE_BASE_URL + devId + '" target="_blank" title="Open device in LibreNMS"><code>' + code + '</code></a>';
            }
            return '<code>' + code + '</code>';
        });
        out = out.replace(/\*\*([^*]+)\*\*/g, function (_, bold) {
            const devId = DEVICE_LINK_MAP[bold];
            if (devId) {
                return '<a href="' + DEVICE_BASE_URL + devId + '" target="_blank" title="Open device in LibreNMS"><strong>' + bold + '</strong></a>';
            }
            return '<strong>' + bold + '</strong>';
        });
        out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
        out = out.replace(/\bdevice_id[=:\s]+(\d+)\b/gi, function (m, id) {
            return '<a href="' + DEVICE_BASE_URL + id + '" target="_blank" title="Open Device #' + id + '">' + m + '</a>';
        });
        return out;
    }

    function renderMd(md) {
        let src = String(md || '').replace(/\r\n/g, '\n');
        src = src.replace(/(^|\n)[ \t]*mermaid[ \t]*\n((?:flowchart|graph|sequenceDiagram|stateDiagram(?:-v2)?|classDiagram|erDiagram)\b[\s\S]*?)(?:\n[ \t]*```+[ \t]*(?=\n|$)|(?=\n[ \t]*(?:---|Legend:)|\n\n|$))/g, function (_, pre, body) {
            return pre + '```mermaid\n' + body.trim() + '\n```';
        });
        const codeBlocks = [];
        const seenMermaid = {};
        const withPlaceholders = src.replace(/```+[ \t]*([a-zA-Z0-9_-]*)[ \t]*\n([\s\S]*?)```+/g, function (_, lang, code) {
            const normLang = (lang || '').toLowerCase();
            if (normLang === 'mermaid') {
                const key = code.trim().replace(/\s+/g, ' ');
                if (seenMermaid[key]) return '\n';
                seenMermaid[key] = true;
            }
            const idx = codeBlocks.length;
            codeBlocks.push({ lang: normLang, code: code });
            return '\n%%CODEBLOCK_' + idx + '%%\n';
        });

        const lines = withPlaceholders.split('\n');
        const html = [];
        let i = 0;

        while (i < lines.length) {
            const line = lines[i];

            const cbMatch = line.trim().match(/^%%CODEBLOCK_(\d+)%%$/);
            if (cbMatch) {
                const cb = codeBlocks[parseInt(cbMatch[1], 10)];
                if ((cb.lang || '').toLowerCase() === 'mermaid') {
                    html.push(
                        '<div class="lnms-ai-mermaid-wrap" style="margin:8px 0;padding:10px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;background:rgba(255,255,255,0.94);overflow-x:auto;">' +
                        '<div class="mermaid">' + esc(cb.code.trim()) + '</div>' +
                        '</div>'
                    );
                } else {
                    html.push(
                        '<div class="lnms-ai-code-wrap" data-code-wrap="1">' +
                        '<div style="position:absolute;top:6px;right:6px;display:flex;gap:4px;align-items:center;z-index:2;">' +
                        '<button type="button" class="lnms-ai-copy-btn" data-dl-code="1" data-lang="' + esc((cb.lang || '').toLowerCase()) + '" style="position:static;white-space:nowrap;" title="Download snippet as file">Download</button>' +
                        '<button type="button" class="lnms-ai-copy-btn" data-copy-code="1" style="position:static;white-space:nowrap;">Copy</button>' +
                        '</div>' +
                        '<pre style="padding:10px 12px;border-radius:6px;overflow-x:auto;font-size:12px;margin:0;"><code>' + esc(cb.code) + '</code></pre>' +
                        '</div>'
                    );
                }
                i++;
                continue;
            }

            // Markdown table detection
            if (line.trim().startsWith('|') && i + 1 < lines.length && /^\s*\|?[\s:-]+\|[\s|:-]*$/.test(lines[i + 1])) {
                const parseRow = function (r) {
                    return r.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map(function (c) { return c.trim(); });
                };
                const headers = parseRow(line);
                i += 2;
                const bodyRows = [];
                while (i < lines.length && lines[i].trim().startsWith('|')) {
                    bodyRows.push(parseRow(lines[i]));
                    i++;
                }
                let tbl = '<div class="lnms-ai-md-table-wrap"><table class="lnms-ai-md-table"><thead><tr>';
                headers.forEach(function (h) { tbl += '<th>' + inlineFormat(h) + '</th>'; });
                tbl += '</tr></thead><tbody>';
                bodyRows.forEach(function (r) {
                    tbl += '<tr>';
                    for (let c = 0; c < headers.length; c++) {
                        tbl += '<td>' + inlineFormat(r[c] || '') + '</td>';
                    }
                    tbl += '</tr>';
                });
                tbl += '</tbody></table></div>';
                html.push(tbl);
                continue;
            }

            if (/^---+$/.test(line.trim())) {
                html.push('<hr style="margin:8px 0;opacity:0.35;">');
                i++;
                continue;
            }

            const h3 = line.match(/^###\s+(.+)$/);
            if (h3) { html.push('<h5 style="margin:10px 0 4px;font-weight:700;">' + inlineFormat(h3[1]) + '</h5>'); i++; continue; }
            const h2 = line.match(/^##\s+(.+)$/);
            if (h2) { html.push('<h4 style="margin:12px 0 6px;font-weight:700;">' + inlineFormat(h2[1]) + '</h4>'); i++; continue; }
            const h1 = line.match(/^#\s+(.+)$/);
            if (h1) { html.push('<h4 style="margin:12px 0 6px;font-weight:700;">' + inlineFormat(h1[1]) + '</h4>'); i++; continue; }

            if (/^\s*[-*]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*[-*]\s+/.test(lines[i])) {
                    items.push('<li>' + inlineFormat(lines[i].replace(/^\s*[-*]\s+/, '')) + '</li>');
                    i++;
                }
                html.push('<ul style="margin:4px 0 6px;padding-left:20px;">' + items.join('') + '</ul>');
                continue;
            }

            if (/^\s*\d+\.\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*\d+\.\s+/.test(lines[i])) {
                    items.push('<li>' + inlineFormat(lines[i].replace(/^\s*\d+\.\s+/, '')) + '</li>');
                    i++;
                }
                html.push('<ol style="margin:4px 0 6px;padding-left:20px;">' + items.join('') + '</ol>');
                continue;
            }

            if (line.trim() === '') {
                html.push('<div style="height:6px;"></div>');
            } else {
                html.push('<div style="line-height:1.5;">' + inlineFormat(line) + '</div>');
            }
            i++;
        }

        return html.join('');
    }

    function copyTextSafeChat(txt) {
        if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            return navigator.clipboard.writeText(txt).catch(function () { return copyFallbackChat(txt); });
        }
        return Promise.resolve(copyFallbackChat(txt));
    }
    function copyFallbackChat(txt) {
        const ta = document.createElement('textarea');
        ta.value = txt;
        ta.setAttribute('readonly', '');
        ta.style.cssText = 'position:fixed;top:-9999px;left:-9999px;opacity:0;';
        document.body.appendChild(ta);
        ta.select();
        try { document.execCommand('copy'); } catch (e) {}
        document.body.removeChild(ta);
    }
    function flashCodeBtn(btn, label, resetLabel) {
        const prevBg = btn.style.background;
        const prevColor = btn.style.color;
        const prevBorder = btn.style.borderColor;
        btn.textContent = label;
        btn.style.background = '#16a34a';
        btn.style.color = '#ffffff';
        btn.style.borderColor = '#16a34a';
        setTimeout(function () {
            btn.textContent = resetLabel;
            btn.style.background = prevBg;
            btn.style.color = prevColor;
            btn.style.borderColor = prevBorder;
        }, 1600);
    }

    function wireCopyButtons(container) {
        container.querySelectorAll('[data-copy-code]').forEach(function (btn) {
            if (btn.__wired) return;
            btn.__wired = true;
            btn.addEventListener('click', function () {
                const wrap = btn.closest('[data-code-wrap]') || btn.parentElement;
                const codeEl = wrap ? wrap.querySelector('code') : null;
                if (!codeEl) return;
                copyTextSafeChat(codeEl.textContent || '').then(function () {
                    flashCodeBtn(btn, '✓ Copied', 'Copy');
                });
            });
        });
        container.querySelectorAll('[data-dl-code]').forEach(function (btn) {
            if (btn.__wired) return;
            btn.__wired = true;
            btn.addEventListener('click', function () {
                const wrap = btn.closest('[data-code-wrap]') || btn.parentElement;
                const codeEl = wrap ? wrap.querySelector('code') : null;
                if (!codeEl) return;
                const lang = (btn.getAttribute('data-lang') || '').toLowerCase();
                const extMap = { yaml: 'yml', yml: 'yml', ansible: 'yml', bash: 'sh', sh: 'sh', shell: 'sh', json: 'json', sql: 'sql', python: 'py', py: 'py', ios: 'cfg', aos: 'cfg', aos8: 'cfg', routeros: 'rsc', config: 'cfg', conf: 'cfg' };
                const ext = extMap[lang] || 'txt';
                const blob = new Blob([codeEl.textContent || ''], { type: 'text/plain;charset=utf-8' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'librenms-ai-snippet.' + ext;
                document.body.appendChild(a);
                a.click();
                document.body.removeChild(a);
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
                flashCodeBtn(btn, '✓ Saved', 'Download');
            });
        });
    }

    function setActiveConv(id) {
        activeConvId = id || null;
        try {
            if (activeConvId) localStorage.setItem(ACTIVE_CONV_KEY, activeConvId);
            else localStorage.removeItem(ACTIVE_CONV_KEY);
        } catch (e) {}
    }

    function openPrintReport(title, items) {
        const win = window.open('', '_blank', 'width=960,height=780');
        if (!win) {
            alert('Please allow pop-ups in your browser to export as PDF.');
            return;
        }
        const nowStr = new Date().toLocaleString();
        const bodyHtml = items.map(function (m) {
            const roleLabel = m.role === 'user' ? 'Question' : 'LibreNMS AI Findings';
            const contentHtml = m.role === 'user' ? '<div style="font-weight:600;">' + esc(m.content) + '</div>' : renderMd(m.content || '');
            let imgsHtml = '';
            if (m.images && m.images.length) {
                imgsHtml = m.images.map(function (img) {
                    const src = img.data ? ('data:' + (img.mimeType || 'image/png') + ';base64,' + img.data) : (img.url || '');
                    return '<div style="margin-top:10px;"><img src="' + src + '" style="max-width:100%;border:1px solid #d1d5db;border-radius:6px;"></div>';
                }).join('');
            }
            let toolsHtml = '';
            if (m.tools && m.tools.length) {
                toolsHtml = '<div style="margin-top:8px;font-size:11px;color:#4b5563;"><strong>Sources checked:</strong> ' +
                    m.tools.map(function (t) { return '<code>' + esc(t.name) + '</code>'; }).join(', ') + '</div>';
            }
            return '<div class="section ' + (m.role === 'user' ? 'sec-user' : 'sec-ai') + '">' +
                '<div class="sec-label">' + roleLabel + '</div>' +
                contentHtml + imgsHtml + toolsHtml +
                '</div>';
        }).join('');

        win.document.write(
            '<!doctype html><html><head><meta charset="utf-8"><base href="' + esc(window.location.origin + '/') + '"><title>' + esc(title) + '</title>' +
            '<style>' +
            'body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111827;margin:28px 34px;line-height:1.5;font-size:13px;}' +
            '.hdr{border-bottom:2px solid #4f46e5;padding-bottom:10px;margin-bottom:18px;display:flex;justify-content:space-between;align-items:flex-end;}' +
            '.hdr h1{margin:0;font-size:20px;color:#1e1b4b;}' +
            '.hdr .meta{font-size:11px;color:#6b7280;text-align:right;}' +
            '.section{margin-bottom:16px;padding:12px 14px;border-radius:8px;page-break-inside:avoid;}' +
            '.sec-user{background:#eef2ff;border-left:4px solid #4f46e5;}' +
            '.sec-ai{background:#f9fafb;border:1px solid #e5e7eb;}' +
            '.sec-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.04em;color:#4f46e5;margin-bottom:6px;}' +
            'table{width:100%;border-collapse:collapse;margin:8px 0;font-size:12px;}' +
            'th,td{border:1px solid #d1d5db;padding:6px 8px;text-align:left;}' +
            'th{background:#f3f4f6;font-weight:700;}' +
            'pre{background:#f3f4f6;padding:10px;border-radius:6px;overflow-x:auto;font-size:11.5px;white-space:pre-wrap;word-break:break-word;}' +
            'code{background:#f3f4f6;padding:1px 4px;border-radius:3px;font-size:12px;}' +
            '.lnms-ai-copy-btn{display:none !important;}' +
            '@media print{body{margin:12mm;} .no-print{display:none;}}' +
            '</style></head><body>' +
            '<div class="hdr"><div><h1>' + esc(title) + '</h1><div style="font-size:12px;color:#4b5563;">Generated by LibreNMS AI (Read-Only MCP &amp; Plugin Bridges)</div></div>' +
            '<div class="meta">Generated: ' + esc(nowStr) + '<br><button class="no-print" onclick="window.print()" style="margin-top:6px;padding:4px 10px;background:#4f46e5;color:#fff;border:none;border-radius:4px;cursor:pointer;">Save as PDF / Print</button></div></div>' +
            bodyHtml +
            '<script>setTimeout(function(){window.print();},250);<\/script>' +
            '</body></html>'
        );
        win.document.close();
    }

    function appendBubble(role, html, tools, images, metaText, rawContent) {
        const wrap = document.createElement('div');
        wrap.style.cssText = 'display:flex;flex-direction:column;flex-shrink:0;width:100%;align-items:' + (role === 'user' ? 'flex-end' : 'flex-start') + ';';

        const card = document.createElement('div');
        if (role === 'user') {
            card.style.cssText = 'background:#4f46e5;color:#fff;padding:10px 14px;border-radius:12px 12px 2px 12px;max-width:80%;word-break:break-word;';
        } else {
            card.className = 'well well-sm';
            card.style.cssText = 'margin:0;padding:12px 14px;border-radius:12px 12px 12px 2px;max-width:94%;width:auto;word-break:break-word;';
        }
        if (images && images.length) {
            const imgWrap = document.createElement('div');
            imgWrap.className = 'ai-msg-images';
            imgWrap.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;align-items:flex-start;';
            images.forEach(function (img) {
                const im = document.createElement('img');
                im.src = img.data ? ('data:' + (img.mimeType || 'image/png') + ';base64,' + img.data) : (img.url || '');
                im.alt = img.tool || 'LibreNMS Graph';
                im.title = 'Click to toggle full size';
                im.style.cssText = 'max-width:min(100%, 460px);max-height:220px;width:auto;height:auto;border-radius:6px;border:1px solid rgba(128,128,128,0.25);background:#fff;display:block;cursor:zoom-in;';
                im.addEventListener('click', function (e) {
                    e.stopPropagation();
                    const expanded = im.dataset.expanded === '1';
                    im.dataset.expanded = expanded ? '0' : '1';
                    im.style.maxWidth = expanded ? 'min(100%, 460px)' : '100%';
                    im.style.maxHeight = expanded ? '220px' : 'none';
                    im.style.cursor = expanded ? 'zoom-in' : 'zoom-out';
                });
                imgWrap.appendChild(im);
            });
            card.appendChild(imgWrap);
        }

        const bodyEl = document.createElement('div');
        bodyEl.className = 'ai-msg-body';
        bodyEl.innerHTML = html;
        card.appendChild(bodyEl);
        wireCopyButtons(card);

        if (tools && tools.length && (USER_PREFS.tools_display || 'collapsed') !== 'hidden') {
            const details = document.createElement('details');
            if ((USER_PREFS.tools_display || 'collapsed') === 'expanded') details.open = true;
            details.style.cssText = 'margin-top:10px;font-size:12px;opacity:0.9;';
            details.innerHTML =
                '<summary style="cursor:pointer;font-weight:600;"><i class="fa fa-wrench"></i> Tools Used (' + tools.length + ')' + (metaText ? ' · ' + esc(metaText) : '') + '</summary>' +
                '<div style="margin-top:6px;display:flex;flex-direction:column;gap:6px;">' +
                tools.map(function (t) {
                    const args = t.arguments && Object.keys(t.arguments).length ? JSON.stringify(t.arguments) : '{}';
                    return '<div style="padding:6px 8px;border:1px solid rgba(128,128,128,0.25);border-radius:4px;">' +
                        '<code>' + esc(t.name) + '</code> ' +
                        '<span class="text-muted">(' + t.duration_ms + 'ms' + (t.truncated ? ', truncated' : '') + (t.is_error ? ', error' : '') + ')</span>' +
                        '<div style="font-size:11px;opacity:0.8;margin-top:2px;">args: <code>' + esc(args) + '</code></div>' +
                        '</div>';
                }).join('') +
                '</div>';
            card.appendChild(details);
        }

        if (role === 'assistant' && rawContent) {
            const bar = document.createElement('div');
            bar.style.cssText = 'margin-top:10px;padding-top:6px;border-top:1px solid rgba(128,128,128,0.2);display:flex;flex-wrap:wrap;gap:6px;align-items:center;';

            if (FEATURES.export !== false) {
                const copyAns = document.createElement('button');
                copyAns.type = 'button';
                copyAns.className = 'btn btn-default btn-xs';
                copyAns.innerHTML = '<i class="fa fa-copy"></i> Copy Answer';
                copyAns.addEventListener('click', function () {
                    navigator.clipboard.writeText(rawContent).then(function () {
                        copyAns.innerHTML = '<i class="fa fa-check"></i> Copied!';
                        setTimeout(function () { copyAns.innerHTML = '<i class="fa fa-copy"></i> Copy Answer'; }, 1500);
                    });
                });

                const pdfAns = document.createElement('button');
                pdfAns.type = 'button';
                pdfAns.className = 'btn btn-default btn-xs';
                pdfAns.innerHTML = '<i class="fa fa-file-pdf-o"></i> PDF';
                pdfAns.addEventListener('click', function () {
                    openPrintReport(FEATURES.report_header_title || 'LibreNMS AI — Answer Report', [{ role: 'assistant', content: rawContent, tools: tools || [], images: images || [] }]);
                });

                bar.appendChild(copyAns);
                bar.appendChild(pdfAns);

                if (tools && tools.length && window.LnmsAiShared) {
                    const evBtn = document.createElement('button');
                    evBtn.type = 'button';
                    evBtn.className = 'btn btn-default btn-xs';
                    evBtn.title = 'Export raw tool evidence, timings & links as JSON';
                    evBtn.innerHTML = '<i class="fa fa-file-code-o"></i> Evidence JSON';
                    evBtn.addEventListener('click', function () {
                        const lastUser = currentMessages.slice().reverse().find(function (m) { return m.role === 'user'; });
                        window.LnmsAiShared.exportRawEvidence({
                            question: lastUser ? lastUser.content : '',
                            reply: rawContent,
                            tools_used: tools
                        });
                    });
                    bar.appendChild(evBtn);
                }

                if (window.LnmsAiShared) {
                    const regBtn = document.createElement('button');
                    regBtn.type = 'button';
                    regBtn.className = 'btn btn-default btn-xs';
                    regBtn.title = 'Regenerate explanation without repeating data collection';
                    regBtn.innerHTML = '<i class="fa fa-refresh"></i> Regenerate';
                    regBtn.addEventListener('click', async function () {
                        const lastUser = currentMessages.slice().reverse().find(function (m) { return m.role === 'user'; });
                        regBtn.disabled = true;
                        regBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Rewriting…';
                        try {
                            const r = await window.LnmsAiShared.regenerateExplanation(
                                lastUser ? lastUser.content : '',
                                rawContent,
                                'concise',
                                modelSelectEl ? modelSelectEl.value : null
                            );
                            if (r && r.ok && r.reply) {
                                bodyEl.innerHTML = renderMd(r.reply);
                                regBtn.innerHTML = '<i class="fa fa-check text-success"></i> Rewritten';
                                setTimeout(function () { regBtn.disabled = false; regBtn.innerHTML = '<i class="fa fa-refresh"></i> Regenerate'; }, 1800);
                            } else {
                                regBtn.disabled = false;
                                regBtn.innerHTML = '<i class="fa fa-refresh"></i> Regenerate';
                            }
                        } catch (e) {
                            regBtn.disabled = false;
                            regBtn.innerHTML = '<i class="fa fa-refresh"></i> Regenerate';
                        }
                    });
                    bar.appendChild(regBtn);
                }
            }

            if (tools && tools.length && window.LnmsAiShared) {
                const freshBadge = document.createElement('span');
                freshBadge.className = 'text-muted';
                freshBadge.style.cssText = 'font-size:11px;margin-left:auto;';
                freshBadge.textContent = window.LnmsAiShared.formatExecutionMeta(tools);
                bar.appendChild(freshBadge);
            }

            if (tools && tools.length) {
                const patBtn = document.createElement('button');
                patBtn.type = 'button';
                patBtn.className = 'btn btn-default btn-xs';
                patBtn.title = 'Save this question + tool sequence so AI reproduces it faster next time';
                patBtn.innerHTML = '<i class="fa fa-thumbs-o-up"></i> Save Pattern';
                patBtn.addEventListener('click', async function () {
                    const lastUser = currentMessages.slice().reverse().find(function (m) { return m.role === 'user'; });
                    const qText = lastUser ? lastUser.content : 'Network investigation';
                    const toolNames = tools.map(function (t) { return t.name; });
                    try {
                        const r = await fetch(KB_PATTERN_URL, {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                            body: JSON.stringify({ question: qText, tools: toolNames, scope: IS_ADMIN ? 'global' : 'personal' })
                        });
                        if (r.ok) {
                            patBtn.className = 'btn btn-success btn-xs';
                            patBtn.innerHTML = '<i class="fa fa-check"></i> Pattern Saved';
                            patBtn.disabled = true;
                        }
                    } catch (e) {}
                });
                bar.appendChild(patBtn);
            }

            const remBtn = document.createElement('button');
            remBtn.type = 'button';
            remBtn.className = 'btn btn-default btn-xs';
            remBtn.title = 'Teach LibreNMS AI a rule or fact from this answer';
            remBtn.innerHTML = '<i class="fa fa-lightbulb-o"></i> Remember';
            remBtn.addEventListener('click', function () {
                const txt = document.getElementById('remember-text');
                const st = document.getElementById('remember-status');
                if (txt) txt.value = rawContent.split('\n').filter(Boolean)[0].slice(0, 260);
                if (st) st.innerHTML = '';
                if (window.jQuery) window.jQuery('#ai-remember-modal').modal('show');
            });
            bar.appendChild(remBtn);

            if (FEATURES.has_digest_webhook) {
                const whBtn = document.createElement('button');
                whBtn.type = 'button';
                whBtn.className = 'btn btn-default btn-xs';
                whBtn.title = 'Send this answer to your configured Slack / Teams / Telegram webhook';
                whBtn.innerHTML = '<i class="fa fa-paper-plane-o"></i> Send to Webhook';
                whBtn.addEventListener('click', async function () {
                    whBtn.disabled = true;
                    whBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Sending…';
                    try {
                        const res = await fetch(@json(route('ai_plugin.digest.send')), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                            body: JSON.stringify({ markdown: rawContent })
                        });
                        const d = await res.json();
                        if (res.ok && d.ok) {
                            whBtn.innerHTML = '<i class="fa fa-check text-success"></i> Sent!';
                            setTimeout(function () { whBtn.disabled = false; whBtn.innerHTML = '<i class="fa fa-paper-plane-o"></i> Send to Webhook'; }, 2000);
                        } else {
                            whBtn.disabled = false;
                            whBtn.innerHTML = '<i class="fa fa-exclamation-triangle text-danger"></i> Failed';
                            setTimeout(function () { whBtn.innerHTML = '<i class="fa fa-paper-plane-o"></i> Send to Webhook'; }, 2500);
                        }
                    } catch (e) {
                        whBtn.disabled = false;
                        whBtn.innerHTML = '<i class="fa fa-paper-plane-o"></i> Send to Webhook';
                    }
                });
                bar.appendChild(whBtn);
            }

            if (FEATURES.has_ticketing) {
                const tkBtn = document.createElement('button');
                tkBtn.type = 'button';
                tkBtn.className = 'btn btn-default btn-xs';
                tkBtn.title = 'Create an incident ticket in Jira / ServiceNow / GLPI / Webhook from this answer';
                tkBtn.innerHTML = '<i class="fa fa-ticket"></i> Create Ticket';
                tkBtn.addEventListener('click', function () {
                    const firstLine = (rawContent.split('\n').find(function (l) { return l.trim() !== ''; }) || 'LibreNMS AI Incident').replace(/^[#*>\s]+/, '').slice(0, 140);
                    const tEl = document.getElementById('ai-ticket-title');
                    const dEl = document.getElementById('ai-ticket-desc');
                    const sEl = document.getElementById('ai-ticket-status');
                    if (tEl) tEl.value = firstLine;
                    if (dEl) dEl.value = rawContent;
                    if (sEl) sEl.innerHTML = '';
                    if (window.jQuery) window.jQuery('#ai-ticket-modal').modal('show');
                });
                bar.appendChild(tkBtn);
            }

            const shareBtn = document.createElement('button');
            shareBtn.type = 'button';
            shareBtn.className = 'btn btn-default btn-xs';
            shareBtn.title = 'Create a read-only shareable team snapshot link for this investigation';
            shareBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
            shareBtn.addEventListener('click', async function () {
                shareBtn.disabled = true;
                shareBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Sharing…';
                try {
                    const lastUserMsg = [...currentMessages].reverse().find(function (m) { return m.role === 'user'; });
                    const qText = lastUserMsg ? String(lastUserMsg.content || '') : '';
                    const firstLine = (rawContent.split('\n').find(function (l) { return l.trim() !== ''; }) || 'LibreNMS AI Investigation').replace(/^[#*>\s]+/, '').slice(0, 120);
                    const res = await fetch(SHARE_URL, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                        body: JSON.stringify({
                            title: qText ? qText.slice(0, 120) : firstLine,
                            question: qText,
                            reply: rawContent,
                            tools_used: tools || [],
                            images: images || []
                        })
                    });
                    const d = await res.json();
                    if (res.ok && d.ok && d.url) {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(d.url).catch(function () {});
                        }
                        shareBtn.innerHTML = '<i class="fa fa-check text-success"></i> Link Copied';
                        const linkEl = document.createElement('a');
                        linkEl.href = d.url;
                        linkEl.target = '_blank';
                        linkEl.rel = 'noopener';
                        linkEl.className = 'btn btn-link btn-xs';
                        linkEl.style.padding = '0 4px';
                        linkEl.textContent = 'Open Snapshot ↗';
                        bar.appendChild(linkEl);
                    } else {
                        shareBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
                        shareBtn.disabled = false;
                    }
                } catch (e) {
                    shareBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
                    shareBtn.disabled = false;
                }
            });
            bar.appendChild(shareBtn);

            const sendFeedback = async function (rating, btnEl, otherBtn) {
                let reason = '';
                if (rating === 'down') {
                    const prompted = window.prompt('Optional: What could be improved in this answer? (Leave blank to skip)');
                    if (prompted === null) return;
                    reason = prompted.trim();
                }
                btnEl.disabled = true;
                otherBtn.disabled = true;
                try {
                    const res = await fetch(FEEDBACK_URL, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                        body: JSON.stringify({
                            rating: rating,
                            reason: reason,
                            model: modelSelectEl ? (modelSelectEl.value || 'default') : 'default',
                            steps: (tools || []).length
                        })
                    });
                    if (res.ok) {
                        btnEl.className = rating === 'up' ? 'btn btn-success btn-xs' : 'btn btn-warning btn-xs';
                    }
                } catch (e) {}
            };
            const fbUp = document.createElement('button');
            fbUp.type = 'button';
            fbUp.className = 'btn btn-default btn-xs';
            fbUp.title = 'Helpful answer';
            fbUp.innerHTML = '<i class="fa fa-thumbs-up"></i>';
            const fbDown = document.createElement('button');
            fbDown.type = 'button';
            fbDown.className = 'btn btn-default btn-xs';
            fbDown.title = 'Needs improvement';
            fbDown.innerHTML = '<i class="fa fa-thumbs-down"></i>';
            fbUp.addEventListener('click', function () { sendFeedback('up', fbUp, fbDown); });
            fbDown.addEventListener('click', function () { sendFeedback('down', fbDown, fbUp); });
            bar.appendChild(fbUp);
            bar.appendChild(fbDown);

            card.appendChild(bar);
        }

        wrap.appendChild(card);
        msgsEl.appendChild(wrap);
        renderMermaidIn(card);
        msgsEl.scrollTop = msgsEl.scrollHeight;
        return wrap;
    }

    function streamBubble(rawMd, tools, images, metaText) {
        const wrap = appendBubble('assistant', '', tools, images, metaText, rawMd);
        const card = wrap.firstElementChild;
        const bodyDiv = card ? card.querySelector('.ai-msg-body') : null;
        if (!card || !bodyDiv) return wrap;

        // Hide footer elements (tools/meta/action bar) until reveal completes, keeping graphs visible at top
        const extras = Array.from(card.children).filter(function (el) {
            return !el.classList.contains('ai-msg-body') && !el.classList.contains('ai-msg-images');
        });
        extras.forEach(function (el) { el.style.display = 'none'; });

        const text = String(rawMd || '');
        const total = text.length;
        if (total === 0) {
            extras.forEach(function (el) { el.style.display = ''; });
            msgsEl.scrollTop = msgsEl.scrollHeight;
            return wrap;
        }

        const step = Math.max(18, Math.min(75, Math.ceil(total / 85)));
        let pos = 0;
        let done = false;
        let userScrolled = false;

        function onUserScroll() {
            const distFromBottom = msgsEl.scrollHeight - msgsEl.scrollTop - msgsEl.clientHeight;
            if (distFromBottom > 48) userScrolled = true;
        }
        msgsEl.addEventListener('wheel', onUserScroll, { passive: true });
        msgsEl.addEventListener('touchmove', onUserScroll, { passive: true });

        function cleanupScrollListeners() {
            msgsEl.removeEventListener('wheel', onUserScroll);
            msgsEl.removeEventListener('touchmove', onUserScroll);
        }

        function finish() {
            if (done) return;
            done = true;
            cleanupScrollListeners();
            bodyDiv.innerHTML = renderMd(text);
            wireCopyButtons(card);
            renderMermaidIn(card);
            extras.forEach(function (el) { el.style.display = ''; });
            if (!userScrolled) {
                msgsEl.scrollTop = msgsEl.scrollHeight;
            }
        }

        card.addEventListener('click', function onSkip() {
            if (!done) { finish(); }
        }, { once: true });

        function tick() {
            if (done) return;
            pos = Math.min(total, pos + step);
            // Snap to next whitespace so words don't flicker mid-letter
            if (pos < total) {
                const nextSp = text.indexOf(' ', pos);
                if (nextSp !== -1 && nextSp - pos < 16) pos = nextSp + 1;
            }
            if (pos >= total) {
                finish();
                return;
            }
            bodyDiv.innerHTML = renderMd(text.slice(0, pos) + ' ▍');
            if (!userScrolled) {
                msgsEl.scrollTop = msgsEl.scrollHeight;
            }
            requestAnimationFrame(tick);
        }
        msgsEl.scrollTop = msgsEl.scrollHeight;
        requestAnimationFrame(tick);
        return wrap;
    }

    function renderMermaidIn(container) {
        const nodes = container.querySelectorAll('.mermaid:not([data-processed])');
        if (!nodes.length) return;
        const run = function () {
            if (!window.mermaid) return;
            try {
                if (!window.__lnmsAiMermaidInit) {
                    window.mermaid.initialize({ startOnLoad: false, theme: 'default', securityLevel: 'antiscript', flowchart: { htmlLabels: false, useMaxWidth: true, padding: 14, nodeSpacing: 40, rankSpacing: 50 } });
                    window.__lnmsAiMermaidInit = true;
                }
                window.mermaid.run({ nodes: Array.from(nodes) });
            } catch (e) {}
        };
        if (window.mermaid) { run(); return; }
        if (!document.getElementById('lnms-ai-mermaid-js')) {
            const s = document.createElement('script');
            s.id = 'lnms-ai-mermaid-js';
            s.src = 'https://cdn.jsdelivr.net/npm/mermaid@10/dist/mermaid.min.js';
            s.onload = run;
            document.head.appendChild(s);
        } else {
            setTimeout(run, 400);
        }
    }

    function renderWelcome() {
        currentMessages = [];
        msgsEl.innerHTML = '';
        appendBubble('assistant',
            '<strong>LibreNMS AI</strong>' +
            '<div style="margin-top:6px;">Ask me to troubleshoot alerts, correlate syslogs/Graylog, inspect Nautobot/Akvorado/Semaphore, or review <strong>Oxidized</strong> switch/router configurations. Your chat history is private to your account.</div>'
        );
    }

    function renderHistoryList(convs) {
        if (!convs || convs.length === 0) {
            historyListEl.innerHTML = '<p class="text-muted" style="margin: 6px;">No saved chats yet.</p>';
            return;
        }
        historyListEl.innerHTML = '';
        convs.forEach(function (c) {
            const row = document.createElement('div');
            const isActive = c.id === activeConvId;
            row.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:6px;padding:6px 8px;border-radius:5px;cursor:pointer;margin-bottom:2px;' +
                (isActive ? 'background:rgba(79,70,229,0.15);font-weight:600;' : '');

            const title = document.createElement('div');
            title.style.cssText = 'flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;';
            title.title = c.title || 'Untitled chat';
            title.textContent = (c.pinned ? '📌 ' : '') + (c.title || 'Untitled chat');
            title.addEventListener('click', function () {
                loadConversation(c.id);
            });

            const pin = document.createElement('button');
            pin.type = 'button';
            pin.innerHTML = '<i class="fa fa-thumb-tack"></i>';
            pin.title = c.pinned ? 'Unpin chat' : 'Pin chat';
            pin.style.cssText = 'background:none;border:none;color:inherit;opacity:' + (c.pinned ? '1' : '0.45') + ';cursor:pointer;font-size:11px;padding:0 3px;';
            pin.addEventListener('click', async function (e) {
                e.stopPropagation();
                await fetch(CONVS_URL + '/' + encodeURIComponent(c.id) + '/pin', {
                    method: 'POST',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                });
                refreshHistory();
            });

            const del = document.createElement('button');
            del.type = 'button';
            del.innerHTML = '&times;';
            del.title = 'Delete chat';
            del.style.cssText = 'background:none;border:none;color:inherit;opacity:0.6;cursor:pointer;font-size:15px;padding:0 4px;';
            del.addEventListener('click', async function (e) {
                e.stopPropagation();
                await fetch(CONVS_URL + '/' + encodeURIComponent(c.id), {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                });
                if (activeConvId === c.id) {
                    setActiveConv(null);
                    renderWelcome();
                }
                refreshHistory();
            });

            row.appendChild(title);
            row.appendChild(pin);
            row.appendChild(del);
            historyListEl.appendChild(row);
        });
    }

    async function refreshHistory() {
        try {
            const q = historySearchEl ? historySearchEl.value.trim() : '';
            const url = q ? (CONVS_URL + '?q=' + encodeURIComponent(q)) : CONVS_URL;
            const res = await fetch(url, { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            renderHistoryList((data && data.conversations) ? data.conversations : []);
        } catch (e) {}
    }

    async function loadConversation(convId) {
        if (!convId) {
            setActiveConv(null);
            renderWelcome();
            refreshHistory();
            return;
        }
        try {
            const res = await fetch(CONVS_URL + '/' + encodeURIComponent(convId), {
                headers: { 'Accept': 'application/json' }
            });
            if (!res.ok) {
                setActiveConv(null);
                renderWelcome();
                refreshHistory();
                return;
            }
            const data = await res.json();
            const msgs = (data.conversation && data.conversation.messages) ? data.conversation.messages : [];
            setActiveConv(convId);
            currentMessages = msgs;
            msgsEl.innerHTML = '';
            if (msgs.length === 0) {
                renderWelcome();
            } else {
                msgs.forEach(function (m) {
                    if (m.role === 'user') appendBubble('user', esc(m.content));
                    else appendBubble('assistant', renderMd(m.content), m.tools || [], m.images || [], m.meta || '', m.content);
                });
            }
            refreshHistory();
        } catch (e) {
            renderWelcome();
        }
    }

    async function streamRequest(payload, onProgress, abortSignal) {
        const res = await fetch(CHAT_STREAM_URL, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'text/event-stream',
                'X-CSRF-TOKEN': CSRF
            },
            body: JSON.stringify(payload),
            signal: abortSignal
        });
        if (!res.ok || !res.body) {
            const fallback = await fetch(CHAT_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify(payload)
            });
            return await fallback.json();
        }

        const reader = res.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        let finalData = null;

        while (true) {
            const chunk = await reader.read();
            if (chunk.done) break;
            buffer += decoder.decode(chunk.value, { stream: true });
            const blocks = buffer.split('\n\n');
            buffer = blocks.pop() || '';
            for (const block of blocks) {
                let evType = 'message';
                let dataStr = '';
                block.split('\n').forEach(function (ln) {
                    if (ln.startsWith('event:')) evType = ln.slice(6).trim();
                    else if (ln.startsWith('data:')) dataStr += ln.slice(5).trim();
                });
                if (!dataStr) continue;
                try {
                    const obj = JSON.parse(dataStr);
                    if (evType === 'progress' && onProgress) onProgress(obj);
                    else if (evType === 'done') finalData = obj;
                    else if (evType === 'error') finalData = { ok: false, error: obj.error || 'Stream error' };
                } catch (e) {}
            }
        }
        return finalData || { ok: false, error: 'Empty response from server.' };
    }

    let activeAbortCtrl = null;
    const cancelBtnEl = document.getElementById('ai-chat-cancel');
    if (cancelBtnEl) {
        cancelBtnEl.addEventListener('click', function () {
            if (activeAbortCtrl) {
                activeAbortCtrl.abort();
                activeAbortCtrl = null;
            }
        });
    }

    const modeBtns = document.querySelectorAll('.ai-mode-btn');
    function syncModeButtons(activeMode) {
        modeBtns.forEach(function (b) {
            const isAct = b.getAttribute('data-mode') === activeMode;
            b.className = 'btn btn-xs ai-mode-btn ' + (isAct ? 'btn-primary' : 'btn-default');
        });
    }
    if (modeBtns.length && window.LnmsAiShared) {
        syncModeButtons(window.LnmsAiShared.getInvestigationMode());
        modeBtns.forEach(function (b) {
            b.addEventListener('click', function () {
                const next = window.LnmsAiShared.setInvestigationMode(b.getAttribute('data-mode'));
                syncModeButtons(next);
            });
        });
    }

    const compareBtnEl = document.getElementById('ai-compare-btn');
    if (compareBtnEl && window.LnmsAiShared) {
        compareBtnEl.addEventListener('click', function () {
            const a = window.prompt('First device or port (e.g. switch-a or switch-a 1/1/1):');
            if (!a || !a.trim()) return;
            const b = window.prompt('Second device or port (e.g. switch-b or switch-b 1/1/1):');
            if (!b || !b.trim()) return;
            send(window.LnmsAiShared.buildComparePrompt(a.trim(), b.trim()));
        });
    }

    async function send(text, extraCtx) {
        if (busy || !text.trim()) return;
        busy = true;
        submitEl.disabled = true;
        if (cancelBtnEl) cancelBtnEl.style.display = 'inline-block';
        inputEl.value = '';
        activeAbortCtrl = new AbortController();

        if (currentMessages.length === 0) msgsEl.innerHTML = '';
        appendBubble('user', esc(text));
        currentMessages.push({ role: 'user', content: text });

        const loading = appendBubble('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span class="ai-live-status" style="opacity:0.85;">Thinking…</span>');
        const statusSpan = loading.querySelector('.ai-live-status');
        const ctx = Object.assign({}, INITIAL_CONTEXT, extraCtx || {});

        try {
            const personaSel = document.getElementById('ai-persona-select');
            const invMode = window.LnmsAiShared ? window.LnmsAiShared.getInvestigationMode() : 'investigate';
            const data = await streamRequest({
                message: text,
                conversation_id: activeConvId,
                model_profile: modelSelectEl ? modelSelectEl.value : 'default',
                persona_id: personaSel ? personaSel.value : 'default',
                investigation_mode: invMode,
                attachment_ids: activeAttachmentIds,
                context: ctx
            }, function (ev) {
                if (statusSpan && ev.text) statusSpan.textContent = ev.text;
            }, activeAbortCtrl.signal);
            loading.remove();

            if (!data || !data.ok) {
                appendBubble('assistant', '<span class="text-danger"><strong>Error:</strong> ' + esc((data && data.error) || 'Request failed') + '</span>');
            } else {
                if (data.conversation_id) setActiveConv(data.conversation_id);
                if (typeof data.my_total_tokens === 'number') {
                    const tokBadge = document.getElementById('ai-my-tokens-badge');
                    if (tokBadge) tokBadge.textContent = data.my_total_tokens.toLocaleString() + ' tokens';
                }
                const tokens = (data.usage && (data.usage.prompt_tokens || data.usage.completion_tokens))
                    ? ((data.usage.prompt_tokens || 0) + (data.usage.completion_tokens || 0)) + ' tokens'
                    : '';
                currentMessages.push({ role: 'assistant', content: data.reply, tools: data.tools_used || [], images: data.images || [], meta: tokens });
                const ansWrap = streamBubble(data.reply, data.tools_used || [], data.images || [], tokens);
                if (data.followups && data.followups.length) {
                    const fuRow = document.createElement('div');
                    fuRow.style.cssText = 'display:flex;flex-wrap:wrap;gap:6px;margin-top:6px;max-width:94%;';
                    data.followups.forEach(function (q) {
                        const chip = document.createElement('button');
                        chip.type = 'button';
                        chip.className = 'btn btn-default btn-xs';
                        chip.style.borderRadius = '12px';
                        chip.innerHTML = '<i class="fa fa-angle-right"></i> ' + esc(q);
                        chip.addEventListener('click', function () { send(q); });
                        fuRow.appendChild(chip);
                    });
                    ansWrap.appendChild(fuRow);
                }
                if (data.pending_actions && data.pending_actions.length) {
                    data.pending_actions.forEach(function (act) {
                        const card = document.createElement('div');
                        card.className = 'alert alert-warning';
                        card.style.cssText = 'margin:8px 0 0;padding:10px 12px;font-size:12px;max-width:94%;border-left:4px solid #d97706;';
                        card.innerHTML =
                            '<div style="font-weight:700;margin-bottom:4px;"><i class="fa fa-shield"></i> Approval Required — Write Action: <code>' + esc(act.tool) + '</code></div>' +
                            '<pre style="margin:6px 0;padding:6px 8px;font-size:11px;max-height:140px;overflow:auto;">' + esc(JSON.stringify(act.arguments || {}, null, 2)) + '</pre>' +
                            '<div style="display:flex;gap:8px;align-items:center;">' +
                                '<button type="button" class="btn btn-success btn-xs act-approve"><i class="fa fa-check"></i> Approve &amp; Execute</button>' +
                                '<button type="button" class="btn btn-default btn-xs act-cancel">Cancel</button>' +
                                '<span class="act-msg" style="font-size:11px;"></span>' +
                            '</div>';
                        const msgEl = card.querySelector('.act-msg');
                        const appBtn = card.querySelector('.act-approve');
                        const canBtn = card.querySelector('.act-cancel');
                        appBtn.addEventListener('click', async function () {
                            appBtn.disabled = true; canBtn.disabled = true;
                            msgEl.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Executing…';
                            try {
                                const r = await fetch(ACTIONS_BASE_URL + '/' + encodeURIComponent(act.id) + '/approve', {
                                    method: 'POST',
                                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                                });
                                const res = await r.json();
                                if (r.ok && res.ok) {
                                    card.className = 'alert alert-success';
                                    card.innerHTML = '<strong><i class="fa fa-check-circle"></i> Executed <code>' + esc(act.tool) + '</code></strong> (logged to LibreNMS Eventlog)' +
                                        '<pre style="margin:6px 0 0;padding:6px 8px;font-size:11px;max-height:180px;overflow:auto;">' + esc(res.output || 'Done') + '</pre>';
                                } else {
                                    card.className = 'alert alert-danger';
                                    msgEl.textContent = 'Failed: ' + (res.error || res.output || 'Unknown error');
                                }
                            } catch (e) {
                                msgEl.textContent = 'Network error: ' + e.message;
                            }
                        });
                        canBtn.addEventListener('click', async function () {
                            await fetch(ACTIONS_BASE_URL + '/' + encodeURIComponent(act.id) + '/cancel', {
                                method: 'POST',
                                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                            });
                            card.className = 'alert alert-default';
                            card.innerHTML = '<span class="text-muted"><i class="fa fa-ban"></i> Cancelled write action <code>' + esc(act.tool) + '</code>.</span>';
                        });
                        ansWrap.appendChild(card);
                        msgsEl.scrollTop = msgsEl.scrollHeight;
                    });
                }
                if (data.suggested_hints && data.suggested_hints.length) {
                    data.suggested_hints.forEach(function (h) {
                        const banner = document.createElement('div');
                        banner.className = 'alert alert-info';
                        banner.style.cssText = 'margin:8px 0 0;padding:8px 10px;font-size:12px;max-width:94%;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;';
                        banner.innerHTML = '<div><strong><i class="fa fa-lightbulb-o"></i> Suggested Learned Hint:</strong> ' + esc(h.text) + '</div>' +
                            '<div style="display:flex;gap:5px;flex-shrink:0;">' +
                            '<button type="button" class="btn btn-xs btn-primary hint-approve" data-scope="personal">Save (Personal)</button>' +
                            (IS_ADMIN ? '<button type="button" class="btn btn-xs btn-success hint-approve" data-scope="global">Save (Global)</button>' : '') +
                            '<button type="button" class="btn btn-xs btn-default hint-dismiss">Dismiss</button>' +
                            '</div>';
                        banner.querySelectorAll('.hint-approve').forEach(function (btn) {
                            btn.addEventListener('click', async function () {
                                const sc = btn.getAttribute('data-scope') || 'personal';
                                const r = await fetch(KB_RULE_URL, {
                                    method: 'POST',
                                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                                    body: JSON.stringify({ text: h.text, scope: sc, source: 'auto_approved' })
                                });
                                if (r.ok) banner.innerHTML = '<span class="text-success"><i class="fa fa-check"></i> Saved to ' + esc(sc) + ' Knowledge Base.</span>';
                            });
                        });
                        banner.querySelector('.hint-dismiss').addEventListener('click', function () { banner.remove(); });
                        ansWrap.appendChild(banner);
                        msgsEl.scrollTop = msgsEl.scrollHeight;
                    });
                }
                refreshHistory();
            }
        } catch (err) {
            loading.remove();
            appendBubble('assistant', '<span class="text-danger"><strong>Network Error:</strong> ' + esc(err.message) + '</span>');
        } finally {
            busy = false;
            submitEl.disabled = false;
            if (cancelBtnEl) cancelBtnEl.style.display = 'none';
            activeAbortCtrl = null;
            inputEl.focus();
        }
    }

    function expandSlashCommand(raw) {
        const trimmed = raw.trim();
        if (!trimmed.startsWith('/')) return trimmed;
        const parts = trimmed.split(/\s+/);
        const cmd = parts[0].toLowerCase();
        const rest = parts.slice(1).join(' ');
        const match = RUNBOOKS.find(function (r) { return r.command.toLowerCase() === cmd; });
        if (!match) return trimmed;
        return rest ? (match.prompt + ' ' + rest) : match.prompt;
    }

    function updateSlashMenu() {
        const val = inputEl.value;
        // @device hostname autocomplete
        const atMatch = val.match(/(^|\s)@([a-zA-Z0-9._-]{1,40})$/);
        if (atMatch && DEVICE_LINK_MAP && Object.keys(DEVICE_LINK_MAP).length > 0) {
            const needle = atMatch[2].toLowerCase();
            const devHits = Object.keys(DEVICE_LINK_MAP).filter(function (h) {
                return h.toLowerCase().includes(needle);
            }).slice(0, 12);
            if (!devHits.length) {
                slashMenuEl.style.display = 'none';
                return;
            }
            slashMenuEl.innerHTML = devHits.map(function (h) {
                return '<div class="ai-at-item" data-host="' + esc(h) + '" style="padding:7px 10px;cursor:pointer;border-bottom:1px solid rgba(128,128,128,0.15);color:#1f2937;">' +
                    '<i class="fa fa-server" style="opacity:0.65;margin-right:5px;"></i><strong>' + esc(h) + '</strong> <span style="opacity:0.65;font-size:11px;">(device_id=' + esc(String(DEVICE_LINK_MAP[h])) + ')</span></div>';
            }).join('');
            slashMenuEl.style.display = 'block';
            slashMenuEl.querySelectorAll('.ai-at-item').forEach(function (item) {
                item.addEventListener('click', function () {
                    const host = item.getAttribute('data-host') || '';
                    inputEl.value = val.replace(/@[a-zA-Z0-9._-]{1,40}$/, host + ' ');
                    slashMenuEl.style.display = 'none';
                    inputEl.focus();
                });
            });
            return;
        }

        if (!val.startsWith('/') || val.includes(' ')) {
            slashMenuEl.style.display = 'none';
            return;
        }
        const needle = val.toLowerCase();
        const matches = RUNBOOKS.filter(function (r) {
            return r.command.toLowerCase().startsWith(needle) || r.label.toLowerCase().includes(needle.slice(1));
        });
        if (!matches.length) {
            slashMenuEl.style.display = 'none';
            return;
        }
        slashMenuEl.innerHTML = matches.map(function (r) {
            return '<div class="ai-slash-item" data-cmd="' + esc(r.command) + '" style="padding:7px 10px;cursor:pointer;border-bottom:1px solid rgba(128,128,128,0.15);color:#1f2937;">' +
                '<strong>' + esc(r.command) + '</strong> <span style="opacity:0.75;">— ' + esc(r.label) + '</span></div>';
        }).join('');
        slashMenuEl.style.display = 'block';
        slashMenuEl.querySelectorAll('.ai-slash-item').forEach(function (item) {
            item.addEventListener('click', function () {
                const cmd = item.getAttribute('data-cmd') || '';
                slashMenuEl.style.display = 'none';
                if (cmd === '/trace' || cmd === '/rule' || cmd === '/audit') {
                    inputEl.value = cmd + ' ';
                    inputEl.focus();
                } else {
                    send(expandSlashCommand(cmd));
                }
            });
        });
    }

    inputEl.addEventListener('input', updateSlashMenu);

    let searchTimer = null;
    if (historySearchEl) {
        historySearchEl.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(refreshHistory, 220);
        });
    }

    if (correlateBtn) {
        correlateBtn.addEventListener('click', function () {
            send(expandSlashCommand('/correlate'));
        });
    }

    formEl.addEventListener('submit', function (e) {
        e.preventDefault();
        slashMenuEl.style.display = 'none';
        send(expandSlashCommand(inputEl.value));
    });

    newBtn.addEventListener('click', function () {
        setActiveConv(null);
        renderWelcome();
        refreshHistory();
        inputEl.focus();
    });

    if (exportBtn) exportBtn.addEventListener('click', function (e) {
        e.preventDefault();
        if (!currentMessages.length) return;
        const rptTitle = FEATURES.report_header_title || 'LibreNMS AI Investigation';
        const lines = ['# ' + rptTitle, 'Generated: ' + new Date().toISOString(), ''];
        currentMessages.forEach(function (m) {
            lines.push(m.role === 'user' ? '## Question' : '## LibreNMS AI');
            lines.push('');
            lines.push(m.content || '');
            if (FEATURES.report_include_tools !== false && m.tools && m.tools.length) {
                lines.push('');
                lines.push('_Tools checked: ' + m.tools.map(function (t) { return '`' + t.name + '`'; }).join(', ') + '_');
            }
            lines.push('');
        });
        const blob = new Blob([lines.join('\n')], { type: 'text/markdown;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'librenms-ai-' + new Date().toISOString().slice(0, 19).replace(/[:T]/g, '-') + '.md';
        document.body.appendChild(a);
        a.click();
        a.remove();
        URL.revokeObjectURL(url);
    });

    if (exportPdfBtn) exportPdfBtn.addEventListener('click', function (e) {
        e.preventDefault();
        if (!currentMessages.length) return;
        const rptTitle = FEATURES.report_header_title || 'LibreNMS AI — Investigation Report';
        const items = currentMessages.map(function (m) {
            return FEATURES.report_include_tools === false
                ? Object.assign({}, m, { tools: [] })
                : m;
        });
        openPrintReport(rptTitle, items);
    });

    if (reportBtn) reportBtn.addEventListener('click', function () {
        const prompt = currentMessages.length > 0
            ? 'Generate a concise, structured NOC Findings Report summarizing our investigation so far. Use these exact sections: ## Executive Summary, ## Affected Devices & Status (Markdown table), ## Root Cause & Key Findings, ## Evidence Collected (LibreNMS / Graylog / Nautobot / Akvorado / Oxidized), and ## Recommended Next Steps.'
            : 'Generate a current NOC Network Health & Findings Report. Check active alerts, recent outages, Graylog error leaders (if available), and Oxidized backup status. Use these exact sections: ## Executive Summary, ## Active Alerts & Affected Devices (Markdown table), ## Key Findings, and ## Recommended Actions.';
        send(prompt);
    });

    const prefSaveBtn = document.getElementById('pref-save-btn');
    if (prefSaveBtn) {
        prefSaveBtn.addEventListener('click', async function () {
            const st = document.getElementById('pref-status');
            st.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving…';
            try {
                const res = await fetch(PREFS_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({
                        default_model_profile: document.getElementById('pref-model').value,
                        response_style: document.getElementById('pref-style').value,
                        tools_display: document.getElementById('pref-tools').value,
                        personal_rules: document.getElementById('pref-rules').value,
                        enable_memories: document.getElementById('pref-memories') ? document.getElementById('pref-memories').checked : true
                    })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    USER_PREFS = data.preferences;
                    if (modelSelectEl && USER_PREFS.default_model_profile) {
                        modelSelectEl.value = USER_PREFS.default_model_profile;
                    }
                    st.innerHTML = '<span class="text-success"><strong>Saved!</strong> Your preferences are active immediately.</span>';
                } else {
                    st.innerHTML = '<span class="text-danger">Failed to save preferences.</span>';
                }
            } catch (err) {
                st.innerHTML = '<span class="text-danger">Error: ' + esc(err.message) + '</span>';
            }
        });
    }

    if (modelSelectEl && USER_PREFS.default_model_profile) {
        modelSelectEl.value = USER_PREFS.default_model_profile;
    }

    const rememberSaveBtn = document.getElementById('remember-save-btn');
    if (rememberSaveBtn) {
        rememberSaveBtn.addEventListener('click', async function () {
            const txt = (document.getElementById('remember-text').value || '').trim();
            const sc = document.getElementById('remember-scope').value || 'personal';
            const st = document.getElementById('remember-status');
            if (!txt) return;
            st.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving…';
            try {
                const res = await fetch(KB_RULE_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({ text: txt, scope: sc, source: 'remember' })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    st.innerHTML = '<span class="text-success"><strong>Saved!</strong> LibreNMS AI will apply this in future chats.</span>';
                    setTimeout(function () { if (window.jQuery) window.jQuery('#ai-remember-modal').modal('hide'); }, 900);
                } else {
                    st.innerHTML = '<span class="text-danger">Failed to save rule.</span>';
                }
            } catch (e) {
                st.innerHTML = '<span class="text-danger">Error: ' + esc(e.message) + '</span>';
            }
        });
    }

    let kbCachedData = null;
    function renderKbMemories() {
        const pRulesEl = document.getElementById('kb-personal-rules');
        const gRulesEl = document.getElementById('kb-global-rules');
        if (!pRulesEl || !kbCachedData) return;
        const filterEl = document.getElementById('kb-search-input');
        const q = filterEl ? (filterEl.value || '').trim().toLowerCase() : '';
        const renderRuleList = function (el, list, scope, canDelete) {
            const filtered = (list || []).filter(function (r) {
                if (!q) return true;
                const src = String(r.source || 'manual').toLowerCase();
                return String(r.text || '').toLowerCase().includes(q) || src.includes(q);
            });
            if (!filtered.length) {
                el.innerHTML = '<p class="text-muted" style="margin:4px 0;">' + (q ? 'No matching memories.' : 'None yet.') + '</p>';
                return;
            }
            el.innerHTML = '';
            filtered.forEach(function (r) {
                const row = document.createElement('div');
                row.style.cssText = 'display:flex;justify-content:space-between;align-items:flex-start;gap:6px;padding:6px 8px;border:1px solid rgba(128,128,128,0.22);border-radius:5px;margin-bottom:5px;';
                const isAi = String(r.source || '') === 'ai_auto';
                const badge = isAi
                    ? '<span class="label label-info" style="font-size:10px;margin-right:4px;">AI-saved</span>'
                    : '<span class="label label-default" style="font-size:10px;margin-right:4px;">Manual</span>';
                row.innerHTML = '<div style="flex:1;">' + badge + esc(r.text || '') + '</div>';
                if (canDelete) {
                    const del = document.createElement('button');
                    del.type = 'button';
                    del.className = 'btn btn-danger btn-xs';
                    del.innerHTML = '&times;';
                    del.addEventListener('click', async function () {
                        const dr = await fetch(KB_RULE_URL + '/' + encodeURIComponent(r.id) + '?scope=' + encodeURIComponent(scope), {
                            method: 'DELETE',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                        });
                        if (dr.ok) loadKnowledgeModal();
                    });
                    row.appendChild(del);
                }
                el.appendChild(row);
            });
        };
        renderRuleList(pRulesEl, kbCachedData.personal_rules || [], 'personal', true);
        renderRuleList(gRulesEl, kbCachedData.global_rules || [], 'global', Boolean(kbCachedData.is_admin));
    }

    const kbSearchInput = document.getElementById('kb-search-input');
    if (kbSearchInput) {
        kbSearchInput.addEventListener('input', renderKbMemories);
    }

    async function loadKnowledgeModal() {
        const pRulesEl = document.getElementById('kb-personal-rules');
        const gRulesEl = document.getElementById('kb-global-rules');
        const patsEl = document.getElementById('kb-patterns-list');
        if (!pRulesEl) return;
        pRulesEl.innerHTML = '<span class="text-muted">Loading…</span>';
        gRulesEl.innerHTML = '<span class="text-muted">Loading…</span>';
        patsEl.innerHTML = '<span class="text-muted">Loading…</span>';
        try {
            const res = await fetch(KB_INDEX_URL, { headers: { 'Accept': 'application/json' } });
            const d = await res.json();
            kbCachedData = d;
            renderKbMemories();

            const allPats = (d.personal_patterns || []).map(function (x) { return Object.assign({ _scope: 'personal', _canDel: true }, x); })
                .concat((d.global_patterns || []).map(function (x) { return Object.assign({ _scope: 'global', _canDel: Boolean(d.is_admin) }, x); }));
            if (!allPats.length) {
                patsEl.innerHTML = '<p class="text-muted" style="margin:4px 0;">No saved query patterns yet. Click <strong>Save Pattern</strong> under any AI answer.</p>';
            } else {
                patsEl.innerHTML = '';
                allPats.forEach(function (p) {
                    const row = document.createElement('div');
                    row.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:6px;padding:6px 8px;border:1px solid rgba(128,128,128,0.22);border-radius:5px;margin-bottom:5px;';
                    row.innerHTML = '<div style="flex:1;"><strong>"' + esc(p.question || '') + '"</strong> <span class="label label-default">' + esc(p._scope) + '</span>' +
                        '<div><code>' + esc((p.tools || []).join(' -> ')) + '</code></div></div>';
                    if (p._canDel) {
                        const del = document.createElement('button');
                        del.type = 'button';
                        del.className = 'btn btn-danger btn-xs';
                        del.innerHTML = '&times;';
                        del.addEventListener('click', async function () {
                            const dr = await fetch(KB_PATTERN_URL + '/' + encodeURIComponent(p.id) + '?scope=' + encodeURIComponent(p._scope), {
                                method: 'DELETE',
                                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                            });
                            if (dr.ok) loadKnowledgeModal();
                        });
                        row.appendChild(del);
                    }
                    patsEl.appendChild(row);
                });
            }
        } catch (e) {
            pRulesEl.innerHTML = '<span class="text-danger">Failed to load knowledge.</span>';
        }
    }

    const ticketSubmitBtn = document.getElementById('ai-ticket-submit');
    if (ticketSubmitBtn) {
        ticketSubmitBtn.addEventListener('click', async function () {
            const tEl = document.getElementById('ai-ticket-title');
            const pEl = document.getElementById('ai-ticket-priority');
            const dEl = document.getElementById('ai-ticket-desc');
            const sEl = document.getElementById('ai-ticket-status');
            if (!tEl || !tEl.value.trim()) return;
            ticketSubmitBtn.disabled = true;
            if (sEl) sEl.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Creating ticket…';
            try {
                const res = await fetch(@json(route('ai_plugin.ticket.create')), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify({
                        title: tEl.value.trim(),
                        priority: pEl ? pEl.value : 'Medium',
                        description: dEl ? dEl.value : ''
                    })
                });
                const d = await res.json();
                if (res.ok && d.ok) {
                    const link = d.ticket_url ? ' — <a href="' + esc(d.ticket_url) + '" target="_blank" rel="noopener">Open ' + esc(d.ticket_id) + '</a>' : (' (' + esc(d.ticket_id) + ')');
                    if (sEl) sEl.innerHTML = '<span class="text-success"><strong>Ticket created!</strong>' + link + '</span>';
                } else {
                    if (sEl) sEl.innerHTML = '<span class="text-danger"><strong>Failed:</strong> ' + esc((d && d.error) || 'Request failed') + '</span>';
                }
            } catch (e) {
                if (sEl) sEl.innerHTML = '<span class="text-danger"><strong>Error:</strong> ' + esc(e.message) + '</span>';
            } finally {
                ticketSubmitBtn.disabled = false;
            }
        });
    }

    const autoFeedBtn = document.getElementById('ai-auto-feed-btn');
    if (autoFeedBtn) {
        autoFeedBtn.addEventListener('click', async function () {
            const body = document.getElementById('ai-auto-feed-body');
            if (!body) return;
            body.innerHTML = '<div class="text-muted"><i class="fa fa-spinner fa-spin"></i> Loading autonomous investigations…</div>';
            try {
                const res = await fetch(@json(route('ai_plugin.autonomous_feed')), { headers: { 'Accept': 'application/json' } });
                const d = await res.json();
                const items = (d && d.items) || [];
                if (!items.length) {
                    body.innerHTML = '<div class="text-muted" style="font-size:12px;">No autonomous investigations recorded yet. Run <code>php artisan ai:watch</code> or <code>php artisan ai:digest</code> to populate this inbox.</div>';
                    return;
                }
                body.innerHTML = items.map(function (it, idx) {
                    const badge = it.kind === 'digest' ? '<span class="label label-info">Digest</span>' : '<span class="label label-warning">Alert Auto-Triage</span>';
                    return '<div class="panel panel-default" style="margin-bottom:10px;">' +
                        '<div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;gap:8px;padding:6px 10px;">' +
                            '<div>' + badge + ' <strong>' + esc(it.title || 'Investigation') + '</strong> <small class="text-muted">(' + esc(String(it.created_at || '').slice(0, 19)) + ' UTC)</small></div>' +
                            '<button type="button" class="btn btn-primary btn-xs auto-cont-btn" data-idx="' + idx + '"><i class="fa fa-comments"></i> Continue in Chat</button>' +
                        '</div>' +
                        '<div class="panel-body" style="padding:8px 10px;font-size:12px;max-height:220px;overflow-y:auto;">' + renderMd(it.markdown || '') + '</div>' +
                    '</div>';
                }).join('');
                body.querySelectorAll('.auto-cont-btn').forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        const it = items[parseInt(btn.getAttribute('data-idx'), 10)];
                        if (!it) return;
                        if (window.jQuery) window.jQuery('#ai-auto-feed-modal').modal('hide');
                        const prompt = it.hostname
                            ? 'Follow up on autonomous investigation "' + it.title + '" for ' + it.hostname + '. Verify current status and suggest next actions.'
                            : 'Follow up on autonomous digest "' + it.title + '" and highlight what still needs attention right now.';
                        send(prompt, it.device_id ? { device_id: it.device_id } : {});
                    });
                });
            } catch (e) {
                body.innerHTML = '<div class="text-danger">Failed to load feed: ' + esc(e.message) + '</div>';
            }
        });
    }

    const kbBtn = document.getElementById('ai-kb-btn');
    if (kbBtn) kbBtn.addEventListener('click', loadKnowledgeModal);

    const kbAddRuleBtn = document.getElementById('kb-add-rule-btn');
    if (kbAddRuleBtn) {
        kbAddRuleBtn.addEventListener('click', async function () {
            const inp = document.getElementById('kb-new-rule-text');
            const sc = document.getElementById('kb-new-rule-scope').value || 'personal';
            const txt = (inp.value || '').trim();
            if (!txt) return;
            const r = await fetch(KB_RULE_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ text: txt, scope: sc, source: 'manual' })
            });
            if (r.ok) {
                inp.value = '';
                loadKnowledgeModal();
            }
        });
    }

    minimizeBtn.addEventListener('click', function () {
        let target = HOME_URL;
        try {
            sessionStorage.setItem(AUTO_OPEN_KEY, '1');
            const prev = sessionStorage.getItem(RETURN_URL_KEY);
            if (prev && !prev.includes('/plugin/ai')) target = prev;
        } catch (e) {}
        window.location.href = target;
    });

    document.querySelectorAll('.ai-quick-prompt').forEach(function (el) {
        el.addEventListener('click', function (e) {
            e.preventDefault();
            send(el.getAttribute('data-prompt') || '');
        });
    });

    document.querySelectorAll('.ai-analyze-alert-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
            const alertId = parseInt(btn.getAttribute('data-alert-id'), 10);
            const deviceId = parseInt(btn.getAttribute('data-device-id'), 10);
            const hostname = btn.getAttribute('data-hostname') || ('device #' + deviceId);
            const rule = btn.getAttribute('data-rule') || ('alert #' + alertId);
            const prompt = 'Analyze active alert #' + alertId + ' ("' + rule + '") on ' + hostname + ' (device_id=' + deviceId + '). Check alert details, recent eventlogs/syslogs/Graylog, relevant port/sensor/routing status, and Oxidized config if helpful.';
            send(prompt, { alert_id: alertId, device_id: deviceId });
        });
    });

    renderHistoryList(INITIAL_CONVS);
    if (activeConvId) {
        loadConversation(activeConvId);
    } else {
        renderWelcome();
    }

    // Attachments & PDF Manuals library
    function renderAttachedChips() {
        if (!activeAttachmentIds.length) {
            attachedChipsEl.style.display = 'none';
            attachedChipsEl.innerHTML = '';
            return;
        }
        attachedChipsEl.style.display = 'flex';
        attachedChipsEl.innerHTML = '';
        activeAttachmentIds.forEach(function (id) {
            const doc = allAttachments.find(function (a) { return a.id === id; });
            if (!doc) return;
            const chip = document.createElement('span');
            chip.className = 'label label-info';
            chip.style.cssText = 'display:inline-flex;align-items:center;gap:5px;padding:4px 8px;font-size:11.5px;';
            chip.innerHTML = '<i class="fa ' + (doc.kind === 'pdf' ? 'fa-file-pdf-o' : 'fa-file-text-o') + '"></i> ' +
                esc(doc.name) + ' <span style="cursor:pointer;font-weight:700;margin-left:3px;" data-rm="' + esc(id) + '">&times;</span>';
            chip.querySelector('[data-rm]').addEventListener('click', function () {
                activeAttachmentIds = activeAttachmentIds.filter(function (x) { return x !== id; });
                renderAttachedChips();
                renderDocsList();
            });
            attachedChipsEl.appendChild(chip);
        });
    }

    function renderDocsList() {
        if (!docsListEl) return;
        if (!allAttachments.length) {
            docsListEl.innerHTML = '<p class="text-muted" style="margin:6px;">Upload vendor PDF manuals, configs, or logs to reference during troubleshooting.</p>';
            return;
        }
        docsListEl.innerHTML = '';
        allAttachments.forEach(function (doc) {
            const isSel = activeAttachmentIds.includes(doc.id);
            const row = document.createElement('div');
            row.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:5px;padding:5px 6px;border-radius:5px;margin-bottom:2px;' +
                (isSel ? 'background:rgba(6,182,212,0.16);font-weight:600;' : '');
            const kb = Math.max(1, Math.round((doc.size_bytes || 0) / 1024));
            const label = document.createElement('div');
            label.style.cssText = 'flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;';
            label.title = doc.name + ' (' + kb + ' KB) — click to attach/detach';
            label.innerHTML = '<i class="fa ' + (doc.kind === 'pdf' ? 'fa-file-pdf-o text-danger' : 'fa-file-text-o') + '"></i> ' + esc(doc.name);
            label.addEventListener('click', function () {
                if (isSel) activeAttachmentIds = activeAttachmentIds.filter(function (x) { return x !== doc.id; });
                else if (activeAttachmentIds.length < 5) activeAttachmentIds.push(doc.id);
                renderAttachedChips();
                renderDocsList();
            });

            const del = document.createElement('button');
            del.type = 'button';
            del.innerHTML = '&times;';
            del.title = 'Delete file';
            del.style.cssText = 'background:none;border:none;color:inherit;opacity:0.6;cursor:pointer;font-size:14px;padding:0 3px;';
            del.addEventListener('click', async function (e) {
                e.stopPropagation();
                await fetch(ATTACHMENTS_URL + '/' + encodeURIComponent(doc.id), {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF }
                });
                allAttachments = allAttachments.filter(function (x) { return x.id !== doc.id; });
                activeAttachmentIds = activeAttachmentIds.filter(function (x) { return x !== doc.id; });
                renderAttachedChips();
                renderDocsList();
            });

            row.appendChild(label);
            row.appendChild(del);
            docsListEl.appendChild(row);
        });
    }

    async function handleFileUpload(file) {
        if (!file) return;
        const fd = new FormData();
        fd.append('file', file);
        const origHtml = attachBtn.innerHTML;
        attachBtn.disabled = true;
        attachBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i>';
        try {
            const res = await fetch(ATTACHMENTS_URL, {
                method: 'POST',
                headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: fd
            });
            const data = await res.json();
            if (res.ok && data.ok && data.attachment) {
                allAttachments.unshift(data.attachment);
                if (activeAttachmentIds.length < 5) activeAttachmentIds.push(data.attachment.id);
                renderAttachedChips();
                renderDocsList();
            } else {
                alert('Upload failed: ' + ((data && data.error) || 'Could not process file'));
            }
        } catch (err) {
            alert('Upload error: ' + err.message);
        } finally {
            attachBtn.disabled = false;
            attachBtn.innerHTML = origHtml;
            fileInputEl.value = '';
        }
    }

    if (attachBtn) attachBtn.addEventListener('click', function () { fileInputEl.click(); });
    if (sidebarUploadBtn) sidebarUploadBtn.addEventListener('click', function () { fileInputEl.click(); });
    if (fileInputEl) fileInputEl.addEventListener('change', function () {
        if (fileInputEl.files && fileInputEl.files[0]) handleFileUpload(fileInputEl.files[0]);
    });

    renderDocsList();
})();
</script>
@endsection
