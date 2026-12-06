<a href="{{ route('ai_plugin.index') }}"><i class="fa fa-magic fa-fw fa-lg" aria-hidden="true"></i> LibreNMS AI</a>
@if(!empty($navbar_button))
<script>
(function () {
    if (window.__lnmsAiBootstrapped) return;
    window.__lnmsAiBootstrapped = true;

    const AI_CHAT_URL = @json(route('ai_plugin.chat'));
    const AI_CONVS_URL = @json(route('ai_plugin.conversations.index'));
    const AI_FULL_URL = @json(route('ai_plugin.index'));
    const AI_SETTINGS_URL = @json(route('ai_plugin.settings'));
    const AI_IS_ADMIN = @json((bool) ($is_admin ?? false));
    const AI_IS_CONFIGURED = @json((bool) ($is_configured ?? false));
    const AI_MODEL = @json((string) ($llm_model ?? ''));
    const AI_USER_ID = @json((int) ($user_id ?? 0));

    // Scoped strictly to the logged-in LibreNMS user_id
    const ACTIVE_CONV_KEY = 'lnms_ai_active_conv_u' + AI_USER_ID;
    const WIDTH_KEY = 'lnms_ai_drawer_width_u' + AI_USER_ID;
    const RETURN_URL_KEY = 'lnms_ai_return_url_u' + AI_USER_ID;
    const AUTO_OPEN_KEY = 'lnms_ai_auto_open_u' + AI_USER_ID;

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function renderMarkdown(md) {
        let html = escapeHtml(md || '');
        html = html.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, lang, code) {
            return '<pre style="background:rgba(0,0,0,0.08);padding:8px 10px;border-radius:6px;overflow-x:auto;font-size:12px;margin:6px 0;"><code>' + code + '</code></pre>';
        });
        html = html.replace(/`([^`]+)`/g, '<code style="background:rgba(0,0,0,0.08);padding:1px 4px;border-radius:4px;font-size:12px;">$1</code>');
        html = html.replace(/^###\s+(.+)$/gm, '<div style="margin:8px 0 4px;font-weight:700;font-size:13px;">$1</div>');
        html = html.replace(/^##\s+(.+)$/gm, '<div style="margin:10px 0 4px;font-weight:700;font-size:14px;">$1</div>');
        html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        html = html.replace(/^\s*[-*]\s+(.+)$/gm, '<li style="margin-left:16px;list-style:disc;">$1</li>');
        html = html.replace(/\n/g, '<br>');
        return html;
    }

    function detectPageContext() {
        const path = window.location.pathname + window.location.search;
        const ctx = { page_path: path };
        const devMatch = path.match(/\/device\/(?:device=)?(\d+)/i);
        if (devMatch) ctx.device_id = parseInt(devMatch[1], 10);
        const portMatch = path.match(/port=(\d+)/i);
        if (portMatch) ctx.port_id = parseInt(portMatch[1], 10);
        const alertMatch = path.match(/alert(?:_id)?=(\d+)/i);
        if (alertMatch) ctx.alert_id = parseInt(alertMatch[1], 10);
        return ctx;
    }

    function clampWidth(w) {
        const maxW = Math.max(380, Math.floor(window.innerWidth * 0.92));
        return Math.max(320, Math.min(maxW, Math.round(w)));
    }

    function getActiveConvId() {
        try { return localStorage.getItem(ACTIVE_CONV_KEY) || ''; } catch (e) { return ''; }
    }

    function setActiveConvId(id) {
        try {
            if (id) localStorage.setItem(ACTIVE_CONV_KEY, id);
            else localStorage.removeItem(ACTIVE_CONV_KEY);
        } catch (e) {}
    }

    function injectNavbarAndDrawer() {
        const nav = document.querySelector('nav.navbar ul.nav.navbar-nav:not(.navbar-right)');
        if (!nav || document.getElementById('lnms-ai-nav-item')) return;

        const li = document.createElement('li');
        li.id = 'lnms-ai-nav-item';
        li.innerHTML =
            '<a href="' + AI_FULL_URL + '" id="lnms-ai-nav-btn" title="Open LibreNMS AI Assistant" ' +
            'style="display:flex;align-items:center;gap:6px;font-weight:600;">' +
            '<span style="display:inline-flex;align-items:center;justify-content:center;width:20px;height:20px;border-radius:50%;background:linear-gradient(135deg,#6366f1,#06b6d4);color:#fff;">' +
            '<svg width="12" height="12" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' +
            '<path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8L12 2z"/>' +
            '</svg></span>' +
            '<span>AI</span></a>';
        nav.appendChild(li);

        let savedWidth = 460;
        try {
            const w = parseInt(localStorage.getItem(WIDTH_KEY) || '', 10);
            if (!isNaN(w) && w >= 320) savedWidth = clampWidth(w);
        } catch (e) {}

        const isDark = document.documentElement.classList.contains('dark') || document.body.classList.contains('dark');
        const borderCol = isDark ? '#374151' : '#e5e7eb';
        const subtleBg = isDark ? '#272f3e' : '#f8fafc';

        const drawer = document.createElement('div');
        drawer.id = 'lnms-ai-drawer';
        drawer.style.cssText =
            'position:fixed;top:0;right:0;width:' + savedWidth + 'px;max-width:95vw;height:100vh;z-index:10050;' +
            'transform:translateX(100%);transition:transform 0.2s ease;' +
            'background:' + (isDark ? '#1e2430' : '#fff') + ';color:' + (isDark ? '#e5e7eb' : '#1f2937') + ';' +
            'box-shadow:-4px 0 24px rgba(0,0,0,0.22);display:flex;flex-direction:column;border-left:1px solid ' + borderCol + ';';

        drawer.innerHTML =
            '<div id="lnms-ai-resize-handle" title="Drag left/right to resize" ' +
            'style="position:absolute;top:0;left:-4px;width:8px;height:100%;cursor:ew-resize;z-index:10051;background:transparent;"></div>' +
            '<div style="padding:12px 14px;border-bottom:1px solid ' + borderCol + ';display:flex;align-items:center;justify-content:space-between;background:' + subtleBg + ';">' +
                '<div style="display:flex;align-items:center;gap:8px;min-width:0;">' +
                    '<span style="display:inline-flex;align-items:center;justify-content:center;width:24px;height:24px;flex-shrink:0;border-radius:6px;background:linear-gradient(135deg,#6366f1,#06b6d4);color:#fff;">' +
                    '<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor"><path d="M12 2l2.4 7.2L22 12l-7.6 2.8L12 22l-2.4-7.2L2 12l7.6-2.8L12 2z"/></svg></span>' +
                    '<div style="min-width:0;"><div style="font-weight:700;font-size:14px;line-height:1.1;">LibreNMS AI</div>' +
                    '<div style="font-size:11px;opacity:0.75;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Read-Only' + (AI_MODEL ? ' · ' + escapeHtml(AI_MODEL) : '') + '</div></div>' +
                '</div>' +
                '<div style="display:flex;align-items:center;gap:5px;flex-shrink:0;">' +
                    '<button type="button" id="lnms-ai-drawer-history-btn" title="My Chat History" style="font-size:12px;padding:3px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;"><i class="fa fa-history"></i></button>' +
                    '<button type="button" id="lnms-ai-drawer-new" title="New Chat" style="font-size:12px;padding:3px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;"><i class="fa fa-plus"></i></button>' +
                    '<a href="' + AI_FULL_URL + '" id="lnms-ai-drawer-full" title="Open Full View" style="font-size:12px;text-decoration:none;padding:3px 7px;border-radius:4px;border:1px solid ' + borderCol + ';color:inherit;">Full ↗</a>' +
                    (AI_IS_ADMIN ? '<a href="' + AI_SETTINGS_URL + '" title="AI Settings" style="font-size:12px;text-decoration:none;padding:3px 7px;border-radius:4px;border:1px solid ' + borderCol + ';color:inherit;"><i class="fa fa-cog"></i></a>' : '') +
                    '<button type="button" id="lnms-ai-drawer-close" title="Close" style="background:none;border:none;font-size:18px;cursor:pointer;color:inherit;padding:0 4px;">&times;</button>' +
                '</div>' +
            '</div>' +
            '<div id="lnms-ai-drawer-history-panel" style="display:none;max-height:220px;overflow-y:auto;border-bottom:1px solid ' + borderCol + ';background:' + subtleBg + ';padding:8px 10px;font-size:12px;"></div>' +
            '<div id="lnms-ai-drawer-ctx" style="padding:6px 14px;font-size:11px;border-bottom:1px solid ' + borderCol + ';opacity:0.85;display:none;"></div>' +
            '<div id="lnms-ai-drawer-msgs" style="flex:1;overflow-y:auto;padding:12px 14px;display:flex;flex-direction:column;gap:10px;font-size:13px;"></div>' +
            '<div style="padding:10px 12px;border-top:1px solid ' + borderCol + ';background:' + subtleBg + ';">' +
                '<div id="lnms-ai-drawer-quick" style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px;"></div>' +
                '<form id="lnms-ai-drawer-form" style="display:flex;gap:6px;">' +
                    '<input type="text" id="lnms-ai-drawer-input" placeholder="Ask about alerts, devices, logs, Oxidized..." ' +
                    'style="flex:1;padding:7px 10px;border-radius:6px;border:1px solid ' + borderCol + ';background:' + (isDark ? '#111827' : '#fff') + ';color:inherit;font-size:13px;" autocomplete="off">' +
                    '<button type="submit" id="lnms-ai-drawer-send" style="padding:7px 12px;border-radius:6px;border:none;background:#4f46e5;color:#fff;font-weight:600;cursor:pointer;">Ask</button>' +
                '</form>' +
            '</div>';

        const styleEl = document.createElement('style');
        styleEl.textContent =
            '@keyframes lnmsAiPulse{0%,80%,100%{opacity:0.25;transform:scale(0.85);}40%{opacity:1;transform:scale(1.1);}}' +
            '.lnms-ai-dots{display:inline-flex;align-items:center;gap:4px;margin-right:7px;vertical-align:middle;}' +
            '.lnms-ai-dots span{width:6px;height:6px;border-radius:50%;background:linear-gradient(135deg,#6366f1,#06b6d4);display:inline-block;animation:lnmsAiPulse 1.3s infinite ease-in-out;}' +
            '.lnms-ai-dots span:nth-child(2){animation-delay:0.2s;}' +
            '.lnms-ai-dots span:nth-child(3){animation-delay:0.4s;}';
        document.head.appendChild(styleEl);

        document.body.appendChild(drawer);

        const handleEl = document.getElementById('lnms-ai-resize-handle');
        const msgsEl = document.getElementById('lnms-ai-drawer-msgs');
        const ctxEl = document.getElementById('lnms-ai-drawer-ctx');
        const quickEl = document.getElementById('lnms-ai-drawer-quick');
        const formEl = document.getElementById('lnms-ai-drawer-form');
        const inputEl = document.getElementById('lnms-ai-drawer-input');
        const sendEl = document.getElementById('lnms-ai-drawer-send');
        const newEl = document.getElementById('lnms-ai-drawer-new');
        const historyBtn = document.getElementById('lnms-ai-drawer-history-btn');
        const historyPanel = document.getElementById('lnms-ai-drawer-history-panel');
        const fullEl = document.getElementById('lnms-ai-drawer-full');

        let activeConvId = getActiveConvId() || null;
        let open = false;
        let busy = false;
        let historyOpen = false;

        // Drag-to-resize from left edge
        let resizing = false;
        handleEl.addEventListener('mousedown', function (e) {
            e.preventDefault();
            resizing = true;
            drawer.style.transition = 'none';
            document.body.style.userSelect = 'none';
            document.body.style.cursor = 'ew-resize';
        });
        handleEl.addEventListener('touchstart', function () {
            resizing = true;
            drawer.style.transition = 'none';
        }, { passive: true });

        function onResizeMove(clientX) {
            if (!resizing) return;
            const nextW = clampWidth(window.innerWidth - clientX);
            drawer.style.width = nextW + 'px';
            savedWidth = nextW;
        }
        window.addEventListener('mousemove', function (e) { onResizeMove(e.clientX); });
        window.addEventListener('touchmove', function (e) {
            if (resizing && e.touches && e.touches[0]) onResizeMove(e.touches[0].clientX);
        }, { passive: true });

        function endResize() {
            if (!resizing) return;
            resizing = false;
            drawer.style.transition = 'transform 0.2s ease';
            document.body.style.userSelect = '';
            document.body.style.cursor = '';
            try { localStorage.setItem(WIDTH_KEY, String(savedWidth)); } catch (e) {}
        }
        window.addEventListener('mouseup', endResize);
        window.addEventListener('touchend', endResize);

        function appendMsg(role, html, tools, images) {
            const box = document.createElement('div');
            box.style.cssText = role === 'user'
                ? 'align-self:flex-end;background:#4f46e5;color:#fff;padding:8px 11px;border-radius:10px 10px 2px 10px;max-width:88%;word-break:break-word;'
                : 'align-self:flex-start;background:' + (isDark ? '#272f3e' : '#f1f5f9') + ';padding:9px 11px;border-radius:10px 10px 10px 2px;max-width:95%;word-break:break-word;';
            box.innerHTML = html;

            if (tools && tools.length) {
                const det = document.createElement('details');
                det.style.cssText = 'margin-top:8px;font-size:11px;opacity:0.85;';
                det.innerHTML = '<summary style="cursor:pointer;font-weight:600;">MCP Tools Used (' + tools.length + ')</summary>' +
                    '<div style="margin-top:4px;display:flex;flex-direction:column;gap:3px;">' +
                    tools.map(function (t) {
                        return '<div><code>' + escapeHtml(t.name) + '</code> (' + t.duration_ms + 'ms)' + (t.is_error ? ' <span style="color:#ef4444;">err</span>' : '') + '</div>';
                    }).join('') + '</div>';
                box.appendChild(det);
            }
            if (images && images.length) {
                images.forEach(function (img) {
                    const im = document.createElement('img');
                    im.src = 'data:' + img.mimeType + ';base64,' + img.data;
                    im.style.cssText = 'max-width:100%;border-radius:6px;margin-top:8px;border:1px solid ' + borderCol + ';';
                    box.appendChild(im);
                });
            }
            msgsEl.appendChild(box);
            msgsEl.scrollTop = msgsEl.scrollHeight;
            return box;
        }

        function renderWelcome() {
            msgsEl.innerHTML = '';
            appendMsg('assistant', AI_IS_CONFIGURED
                ? 'Hi! Ask me anything about your LibreNMS alerts, devices, ports, BGP/OSPF, syslogs, or Oxidized configs.'
                : 'LibreNMS AI needs configuration first. ' + (AI_IS_ADMIN ? '<a href="' + AI_SETTINGS_URL + '">Configure MCP & LLM →</a>' : 'Please contact an admin.'));
        }

        async function loadConversation(convId) {
            if (!convId) {
                activeConvId = null;
                setActiveConvId('');
                renderWelcome();
                return;
            }
            try {
                const res = await fetch(AI_CONVS_URL + '/' + encodeURIComponent(convId), {
                    headers: { 'Accept': 'application/json' }
                });
                if (!res.ok) {
                    activeConvId = null;
                    setActiveConvId('');
                    renderWelcome();
                    return;
                }
                const data = await res.json();
                const msgs = (data.conversation && data.conversation.messages) ? data.conversation.messages : [];
                activeConvId = convId;
                setActiveConvId(convId);
                msgsEl.innerHTML = '';
                if (msgs.length === 0) {
                    renderWelcome();
                    return;
                }
                msgs.forEach(function (m) {
                    if (m.role === 'user') appendMsg('user', escapeHtml(m.content));
                    else appendMsg('assistant', renderMarkdown(m.content), m.tools || [], m.images || []);
                });
            } catch (e) {
                renderWelcome();
            }
        }

        async function refreshHistoryPanel() {
            historyPanel.innerHTML = '<div style="opacity:0.7;">Loading your chat history…</div>';
            try {
                const res = await fetch(AI_CONVS_URL, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                const convs = (data && data.conversations) ? data.conversations : [];
                if (convs.length === 0) {
                    historyPanel.innerHTML = '<div style="opacity:0.7;">No saved chats yet. Your conversations are private to your account.</div>';
                    return;
                }
                historyPanel.innerHTML = '';
                convs.forEach(function (c) {
                    const row = document.createElement('div');
                    const isActive = c.id === activeConvId;
                    row.style.cssText = 'display:flex;align-items:center;justify-content:space-between;gap:6px;padding:5px 6px;border-radius:5px;cursor:pointer;' +
                        (isActive ? 'background:rgba(79,70,229,0.16);font-weight:600;' : '');
                    const title = document.createElement('div');
                    title.style.cssText = 'flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;';
                    title.textContent = c.title || 'Untitled chat';
                    title.addEventListener('click', function () {
                        loadConversation(c.id);
                        historyOpen = false;
                        historyPanel.style.display = 'none';
                    });

                    const del = document.createElement('button');
                    del.type = 'button';
                    del.innerHTML = '&times;';
                    del.title = 'Delete chat';
                    del.style.cssText = 'background:none;border:none;color:inherit;opacity:0.6;cursor:pointer;font-size:14px;padding:0 4px;';
                    del.addEventListener('click', async function (e) {
                        e.stopPropagation();
                        const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                        await fetch(AI_CONVS_URL + '/' + encodeURIComponent(c.id), {
                            method: 'DELETE',
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                        });
                        if (activeConvId === c.id) {
                            activeConvId = null;
                            setActiveConvId('');
                            renderWelcome();
                        }
                        refreshHistoryPanel();
                    });

                    row.appendChild(title);
                    row.appendChild(del);
                    historyPanel.appendChild(row);
                });
            } catch (e) {
                historyPanel.innerHTML = '<div style="color:#ef4444;">Failed to load history.</div>';
            }
        }

        function initQuickPrompts() {
            const ctx = detectPageContext();
            const prompts = [];
            if (ctx.device_id) {
                ctxEl.style.display = 'block';
                ctxEl.textContent = 'Context: Device #' + ctx.device_id + (ctx.port_id ? ' · Port #' + ctx.port_id : '');
                prompts.push('Summarize alerts, recent logs & health for this device');
                prompts.push('Check Oxidized config for this device');
            } else {
                ctxEl.style.display = 'none';
                prompts.push('Summarize all active alerts right now');
                prompts.push('Which devices have recent outages or down ports?');
            }
            quickEl.innerHTML = '';
            prompts.forEach(function (p) {
                const b = document.createElement('button');
                b.type = 'button';
                b.textContent = p;
                b.style.cssText = 'font-size:11px;padding:3px 8px;border-radius:12px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';
                b.addEventListener('click', function () { sendQuestion(p); });
                quickEl.appendChild(b);
            });
        }

        function setDrawerOpen(state) {
            open = state;
            drawer.style.transform = open ? 'translateX(0)' : 'translateX(100%)';
            if (open) {
                initQuickPrompts();
                activeConvId = getActiveConvId() || null;
                loadConversation(activeConvId);
                setTimeout(function () { inputEl.focus(); }, 220);
            }
        }

        async function sendQuestion(text) {
            if (busy || !text.trim()) return;
            if (!AI_IS_CONFIGURED) {
                appendMsg('assistant', 'LibreNMS AI is not configured yet. ' + (AI_IS_ADMIN ? '<a href="' + AI_SETTINGS_URL + '">Open Settings</a> to configure MCP & LLM.' : 'Ask an administrator to configure it.'));
                return;
            }
            busy = true;
            sendEl.disabled = true;
            inputEl.value = '';

            appendMsg('user', escapeHtml(text));
            const thinking = appendMsg('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span style="opacity:0.8;">Thinking…</span>');

            try {
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const res = await fetch(AI_CHAT_URL, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf
                    },
                    body: JSON.stringify({
                        message: text,
                        conversation_id: activeConvId,
                        context: detectPageContext()
                    })
                });
                const data = await res.json();
                thinking.remove();
                if (!res.ok || !data.ok) {
                    appendMsg('assistant', '<span style="color:#ef4444;">Error: ' + escapeHtml(data.error || 'Request failed') + '</span>');
                } else {
                    if (data.conversation_id) {
                        activeConvId = data.conversation_id;
                        setActiveConvId(activeConvId);
                    }
                    appendMsg('assistant', renderMarkdown(data.reply), data.tools_used || [], data.images || []);
                    if (historyOpen) refreshHistoryPanel();
                }
            } catch (err) {
                thinking.remove();
                appendMsg('assistant', '<span style="color:#ef4444;">Network error: ' + escapeHtml(err.message) + '</span>');
            } finally {
                busy = false;
                sendEl.disabled = false;
                inputEl.focus();
            }
        }

        document.getElementById('lnms-ai-nav-btn').addEventListener('click', function (e) {
            if (e.metaKey || e.ctrlKey || e.shiftKey) return;
            e.preventDefault();
            setDrawerOpen(!open);
        });

        document.getElementById('lnms-ai-drawer-close').addEventListener('click', function () {
            setDrawerOpen(false);
        });

        newEl.addEventListener('click', function () {
            activeConvId = null;
            setActiveConvId('');
            renderWelcome();
            if (historyOpen) refreshHistoryPanel();
            inputEl.focus();
        });

        historyBtn.addEventListener('click', function () {
            historyOpen = !historyOpen;
            historyPanel.style.display = historyOpen ? 'block' : 'none';
            if (historyOpen) refreshHistoryPanel();
        });

        fullEl.addEventListener('click', function () {
            try {
                if (!window.location.pathname.startsWith('/plugin/ai')) {
                    sessionStorage.setItem(RETURN_URL_KEY, window.location.href);
                }
            } catch (e) {}
        });

        formEl.addEventListener('submit', function (e) {
            e.preventDefault();
            sendQuestion(inputEl.value);
        });

        try {
            if (sessionStorage.getItem(AUTO_OPEN_KEY) === '1' && !window.location.pathname.startsWith('/plugin/ai')) {
                sessionStorage.removeItem(AUTO_OPEN_KEY);
                setDrawerOpen(true);
            }
        } catch (e) {}
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', injectNavbarAndDrawer);
    } else {
        injectNavbarAndDrawer();
    }
})();
</script>
@endif
