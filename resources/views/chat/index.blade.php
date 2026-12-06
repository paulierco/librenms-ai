@extends('layouts.librenmsv1')

@section('title', 'LibreNMS AI')

@section('content')
<div class="container-fluid" style="padding: 15px 20px 30px;">
    <div class="row" style="margin-bottom: 14px;">
        <div class="col-md-7">
            <h3 style="margin: 0; display:flex; align-items:center; gap:10px;">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:linear-gradient(135deg,#6366f1,#06b6d4);color:#fff;">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">
                        <path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8L12 2z"/>
                    </svg>
                </span>
                <span>LibreNMS AI</span>
                <span class="label label-info" style="font-size:11px;">Read-Only</span>
                @if($llmModel !== '')
                    <span class="label label-default" style="font-size:11px;">{{ $llmModel }}</span>
                @endif
            </h3>
        </div>
        <div class="col-md-5 text-right">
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
            <div class="panel panel-default">
                <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;">
                    <strong><i class="fa fa-history"></i> My Chat History</strong>
                    <span class="label label-default" style="font-size:10px;" title="Visible only to your LibreNMS account">Private</span>
                </div>
                <div id="ai-history-list" class="panel-body" style="padding: 6px; max-height: 220px; overflow-y: auto; font-size: 12px;">
                    @if(count($conversations) === 0)
                        <p class="text-muted" style="margin: 6px;">No saved chats yet.</p>
                    @endif
                </div>
            </div>

            <div class="panel panel-default">
                <div class="panel-heading">
                    <strong><i class="fa fa-exclamation-triangle text-danger"></i> Active Alerts ({{ count($activeAlerts) }})</strong>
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
            <div class="panel panel-default" style="display:flex; flex-direction:column; height: 76vh; min-height: 520px;">
                <div id="ai-chat-messages" class="panel-body" style="flex:1; overflow-y:auto; display:flex; flex-direction:column; gap:12px;"></div>
                <div class="panel-footer">
                    <form id="ai-chat-form" style="display:flex; gap:8px;">
                        <input type="text"
                               id="ai-chat-input"
                               class="form-control"
                               placeholder="Ask about an alert, device, port errors, BGP peer, or Oxidized config..."
                               value="{{ $initialPrompt }}"
                               autocomplete="off"
                               @if(!$isConfigured) disabled @endif>
                        <button type="submit" id="ai-chat-submit" class="btn btn-primary" @if(!$isConfigured) disabled @endif>
                            <i class="fa fa-paper-plane"></i> Ask
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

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
</style>

<script>
(function () {
    const CHAT_URL = @json(route('ai_plugin.chat'));
    const CONVS_URL = @json(route('ai_plugin.conversations.index'));
    const HOME_URL = @json(url('/'));
    const USER_ID = @json((int) ($userId ?? 0));
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    const INITIAL_CONVS = @json($conversations ?? []);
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
    const formEl = document.getElementById('ai-chat-form');
    const inputEl = document.getElementById('ai-chat-input');
    const submitEl = document.getElementById('ai-chat-submit');
    const newBtn = document.getElementById('ai-new-btn');
    const minimizeBtn = document.getElementById('ai-minimize-btn');

    let activeConvId = null;
    try { activeConvId = localStorage.getItem(ACTIVE_CONV_KEY) || null; } catch (e) {}
    let busy = false;

    function esc(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function renderMd(md) {
        let html = esc(md || '');
        html = html.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, lang, code) {
            return '<pre style="padding:10px;border-radius:6px;overflow-x:auto;font-size:12px;margin:8px 0;"><code>' + code + '</code></pre>';
        });
        html = html.replace(/`([^`]+)`/g, '<code>$1</code>');
        html = html.replace(/^###\s+(.+)$/gm, '<h5 style="margin:10px 0 4px;font-weight:700;">$1</h5>');
        html = html.replace(/^##\s+(.+)$/gm, '<h4 style="margin:12px 0 6px;font-weight:700;">$1</h4>');
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/^\s*[-*]\s+(.+)$/gm, '<li style="margin-left:18px;list-style:disc;">$1</li>');
        html = html.replace(/\n/g, '<br>');
        return html;
    }

    function setActiveConv(id) {
        activeConvId = id || null;
        try {
            if (activeConvId) localStorage.setItem(ACTIVE_CONV_KEY, activeConvId);
            else localStorage.removeItem(ACTIVE_CONV_KEY);
        } catch (e) {}
    }

    function appendBubble(role, html, tools, images, metaText) {
        const wrap = document.createElement('div');
        wrap.style.display = 'flex';
        wrap.style.flexDirection = 'column';
        wrap.style.alignItems = role === 'user' ? 'flex-end' : 'flex-start';

        const card = document.createElement('div');
        if (role === 'user') {
            card.style.cssText = 'background:#4f46e5;color:#fff;padding:10px 14px;border-radius:12px 12px 2px 12px;max-width:80%;word-break:break-word;';
        } else {
            card.className = 'well well-sm';
            card.style.cssText = 'margin:0;padding:12px 14px;border-radius:12px 12px 12px 2px;max-width:92%;word-break:break-word;';
        }
        card.innerHTML = html;

        if (tools && tools.length) {
            const details = document.createElement('details');
            details.style.cssText = 'margin-top:10px;font-size:12px;opacity:0.9;';
            details.innerHTML =
                '<summary style="cursor:pointer;font-weight:600;"><i class="fa fa-wrench"></i> MCP Tools Used (' + tools.length + ')' + (metaText ? ' · ' + esc(metaText) : '') + '</summary>' +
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

        if (images && images.length) {
            images.forEach(function (img) {
                const im = document.createElement('img');
                im.src = 'data:' + img.mimeType + ';base64,' + img.data;
                im.alt = img.tool || 'LibreNMS Graph';
                im.style.cssText = 'max-width:100%;border-radius:6px;margin-top:10px;border:1px solid rgba(128,128,128,0.3);';
                card.appendChild(im);
            });
        }

        wrap.appendChild(card);
        msgsEl.appendChild(wrap);
        msgsEl.scrollTop = msgsEl.scrollHeight;
        return wrap;
    }

    function renderWelcome() {
        msgsEl.innerHTML =
            '<div class="well well-sm" style="margin: 0; max-width: 90%;">' +
            '<strong>LibreNMS AI</strong>' +
            '<p style="margin: 6px 0 0;">Ask me to troubleshoot alerts, correlate syslogs/eventlogs, inspect interfaces/BGP/OSPF, or search &amp; review <strong>Oxidized</strong> switch/router configurations. Your chat history is private to your account.</p>' +
            '</div>';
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
            title.textContent = c.title || 'Untitled chat';
            title.addEventListener('click', function () {
                loadConversation(c.id);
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
            row.appendChild(del);
            historyListEl.appendChild(row);
        });
    }

    async function refreshHistory() {
        try {
            const res = await fetch(CONVS_URL, { headers: { 'Accept': 'application/json' } });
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
            msgsEl.innerHTML = '';
            if (msgs.length === 0) {
                renderWelcome();
            } else {
                msgs.forEach(function (m) {
                    if (m.role === 'user') appendBubble('user', esc(m.content));
                    else appendBubble('assistant', renderMd(m.content), m.tools || [], m.images || [], m.meta || '');
                });
            }
            refreshHistory();
        } catch (e) {
            renderWelcome();
        }
    }

    async function send(text, extraCtx) {
        if (busy || !text.trim()) return;
        busy = true;
        submitEl.disabled = true;
        inputEl.value = '';

        appendBubble('user', esc(text));
        const loading = appendBubble('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span style="opacity:0.8;">Thinking…</span>');
        const ctx = Object.assign({}, INITIAL_CONTEXT, extraCtx || {});

        try {
            const res = await fetch(CHAT_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': CSRF
                },
                body: JSON.stringify({
                    message: text,
                    conversation_id: activeConvId,
                    context: ctx
                })
            });
            const data = await res.json();
            loading.remove();

            if (!res.ok || !data.ok) {
                appendBubble('assistant', '<span class="text-danger"><strong>Error:</strong> ' + esc(data.error || 'Request failed') + '</span>');
            } else {
                if (data.conversation_id) {
                    setActiveConv(data.conversation_id);
                }
                const tokens = (data.usage && (data.usage.prompt_tokens || data.usage.completion_tokens))
                    ? ((data.usage.prompt_tokens || 0) + (data.usage.completion_tokens || 0)) + ' tokens'
                    : '';
                appendBubble('assistant', renderMd(data.reply), data.tools_used || [], data.images || [], tokens);
                refreshHistory();
            }
        } catch (err) {
            loading.remove();
            appendBubble('assistant', '<span class="text-danger"><strong>Network Error:</strong> ' + esc(err.message) + '</span>');
        } finally {
            busy = false;
            submitEl.disabled = false;
            inputEl.focus();
        }
    }

    formEl.addEventListener('submit', function (e) {
        e.preventDefault();
        send(inputEl.value);
    });

    newBtn.addEventListener('click', function () {
        setActiveConv(null);
        renderWelcome();
        refreshHistory();
        inputEl.focus();
    });

    minimizeBtn.addEventListener('click', function () {
        let target = HOME_URL;
        try {
            sessionStorage.setItem(AUTO_OPEN_KEY, '1');
            const prev = sessionStorage.getItem(RETURN_URL_KEY);
            if (prev && !prev.includes('/plugin/ai')) {
                target = prev;
            }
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
            const prompt = 'Analyze active alert #' + alertId + ' ("' + rule + '") on ' + hostname + ' (device_id=' + deviceId + '). Check alert details, recent eventlogs/syslogs, relevant port/sensor/routing status, and Oxidized config if helpful.';
            send(prompt, { alert_id: alertId, device_id: deviceId });
        });
    });

    renderHistoryList(INITIAL_CONVS);
    if (activeConvId) {
        loadConversation(activeConvId);
    } else {
        renderWelcome();
    }
})();
</script>
@endsection
