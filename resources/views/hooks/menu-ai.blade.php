<a href="{{ route('ai_plugin.index') }}"><i class="fa fa-magic fa-fw fa-lg" aria-hidden="true"></i> LibreNMS AI</a>
@if(!empty($navbar_button))
@include('ai_plugin::partials.ai-shared-js')
<script>
(function () {
    if (window.__lnmsAiBootstrapped) return;
    window.__lnmsAiBootstrapped = true;

    const AI_CHAT_STREAM_URL = @json(route('ai_plugin.chat.stream'));
    const AI_CHAT_URL = @json(route('ai_plugin.chat'));
    const AI_CONVS_URL = @json(route('ai_plugin.conversations.index'));
    const AI_FULL_URL = @json(route('ai_plugin.index'));
    const AI_SETTINGS_URL = @json(route('ai_plugin.settings'));
    const AI_IS_ADMIN = @json((bool) ($is_admin ?? false));
    const AI_IS_CONFIGURED = @json((bool) ($is_configured ?? false));
    const AI_MODEL = @json((string) ($llm_model ?? ''));
    const AI_USER_ID = @json((int) ($user_id ?? 0));
    const AI_MODEL_CHOICES = @json($model_choices ?? []);
    const AI_RUNBOOKS = @json($runbooks ?? []);
    const AI_DEVICE_BASE = @json(url('/device/device='));
    const AI_ACTIONS_BASE = @json(url('/plugin/ai/actions'));
    const AI_CSRF_FALLBACK = @json(csrf_token());
    let drawerLastPrompt = '';

    function getDrawerCsrf() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || AI_CSRF_FALLBACK || '';
    }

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

    function inlineFormat(s) {
        let out = escapeHtml(s);
        out = out.replace(/\[([^\]]+)\]\(((?:\/|https?:\/\/)[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;">$1</a>');
        out = out.replace(/`([^`]+)`/g, '<code style="background:rgba(128,128,128,0.16);padding:1px 4px;border-radius:4px;font-size:12px;">$1</code>');
        out = out.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        out = out.replace(/\*([^*]+)\*/g, '<em>$1</em>');
        out = out.replace(/\bdevice_id[=:\s]+(\d+)\b/gi, function (m, id) {
            return '<a href="' + AI_DEVICE_BASE + id + '" target="_blank" style="text-decoration:underline;">' + m + '</a>';
        });
        return out;
    }

    function renderMarkdown(md) {
        let src = String(md || '').replace(/\r\n/g, '\n');
        src = src.replace(/(^|\n)[ \t]*mermaid[ \t]*\n((?:flowchart|graph|sequenceDiagram|stateDiagram(?:-v2)?|classDiagram|erDiagram)\b[\s\S]*?)(?:\n[ \t]*```+[ \t]*(?=\n|$)|(?=\n[ \t]*(?:---|Legend:)|\n\n|$))/g, function (_, pre, body) {
            return pre + '```mermaid\n' + body.trim() + '\n```';
        });
        const codeBlocks = [];
        const seenMermaid = {};
        const withPh = src.replace(/```+[ \t]*([a-zA-Z0-9_-]*)[ \t]*\n([\s\S]*?)```+/g, function (_, lang, code) {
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

        const lines = withPh.split('\n');
        const html = [];
        let i = 0;

        while (i < lines.length) {
            const line = lines[i];
            const cbMatch = line.trim().match(/^%%CODEBLOCK_(\d+)%%$/);
            if (cbMatch) {
                const cb = codeBlocks[parseInt(cbMatch[1], 10)];
                if ((cb.lang || '').toLowerCase() === 'mermaid') {
                    html.push(
                        '<div style="margin:6px 0;padding:8px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;background:rgba(255,255,255,0.94);overflow-x:auto;">' +
                        '<div class="mermaid">' + escapeHtml(cb.code.trim()) + '</div>' +
                        '</div>'
                    );
                } else {
                    html.push(
                        '<div data-code-wrap="1" style="position:relative;margin:6px 0;">' +
                        '<div style="position:absolute;top:5px;right:5px;display:flex;gap:4px;align-items:center;z-index:2;">' +
                        '<button type="button" data-drawer-dl="1" data-lang="' + escapeHtml((cb.lang || '').toLowerCase()) + '" style="font-size:10px;padding:2px 6px;border-radius:4px;border:1px solid rgba(128,128,128,0.35);background:rgba(128,128,128,0.2);color:inherit;cursor:pointer;white-space:nowrap;">Save</button>' +
                        '<button type="button" data-drawer-copy="1" style="font-size:10px;padding:2px 6px;border-radius:4px;border:1px solid rgba(128,128,128,0.35);background:rgba(128,128,128,0.2);color:inherit;cursor:pointer;white-space:nowrap;">Copy</button>' +
                        '</div>' +
                        '<pre style="background:rgba(0,0,0,0.08);padding:8px 10px;border-radius:6px;overflow-x:auto;font-size:12px;margin:0;"><code>' + escapeHtml(cb.code) + '</code></pre>' +
                        '</div>'
                    );
                }
                i++;
                continue;
            }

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
                let tbl = '<div style="overflow-x:auto;margin:6px 0;"><table style="width:100%;border-collapse:collapse;font-size:11.5px;"><thead><tr>';
                headers.forEach(function (h) {
                    tbl += '<th style="padding:4px 7px;border:1px solid rgba(128,128,128,0.28);background:rgba(128,128,128,0.12);text-align:left;">' + inlineFormat(h) + '</th>';
                });
                tbl += '</tr></thead><tbody>';
                bodyRows.forEach(function (r) {
                    tbl += '<tr>';
                    for (let c = 0; c < headers.length; c++) {
                        tbl += '<td style="padding:4px 7px;border:1px solid rgba(128,128,128,0.28);text-align:left;vertical-align:top;">' + inlineFormat(r[c] || '') + '</td>';
                    }
                    tbl += '</tr>';
                });
                tbl += '</tbody></table></div>';
                html.push(tbl);
                continue;
            }

            const h3 = line.match(/^###\s+(.+)$/);
            if (h3) { html.push('<div style="margin:8px 0 4px;font-weight:700;font-size:13px;">' + inlineFormat(h3[1]) + '</div>'); i++; continue; }
            const h2 = line.match(/^##\s+(.+)$/);
            if (h2) { html.push('<div style="margin:10px 0 4px;font-weight:700;font-size:14px;">' + inlineFormat(h2[1]) + '</div>'); i++; continue; }

            if (/^\s*[-*]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*[-*]\s+/.test(lines[i])) {
                    items.push('<li>' + inlineFormat(lines[i].replace(/^\s*[-*]\s+/, '')) + '</li>');
                    i++;
                }
                html.push('<ul style="margin:4px 0;padding-left:18px;">' + items.join('') + '</ul>');
                continue;
            }

            if (line.trim() === '') {
                html.push('<div style="height:5px;"></div>');
            } else {
                html.push('<div style="line-height:1.45;">' + inlineFormat(line) + '</div>');
            }
            i++;
        }

        return html.join('');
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
            '<div style="flex-shrink:0;padding:12px 14px;border-bottom:1px solid ' + borderCol + ';display:flex;align-items:center;justify-content:space-between;background:' + subtleBg + ';">' +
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
            '<div id="lnms-ai-drawer-history-panel" style="display:none;flex-shrink:0;max-height:220px;overflow-y:auto;border-bottom:1px solid ' + borderCol + ';background:' + subtleBg + ';padding:8px 10px;font-size:12px;"></div>' +
            '<div id="lnms-ai-drawer-ctx" style="flex-shrink:0;padding:6px 14px;font-size:11px;border-bottom:1px solid ' + borderCol + ';opacity:0.85;display:none;"></div>' +
            '<div id="lnms-ai-drawer-msgs" style="flex:1;min-height:0;overflow-y:auto;padding:12px 14px;display:flex;flex-direction:column;gap:10px;font-size:13px;"></div>' +
            '<div style="flex-shrink:0;padding:10px 12px;border-top:1px solid ' + borderCol + ';background:' + subtleBg + ';position:relative;">' +
                '<div id="lnms-ai-drawer-slash" style="display:none;position:absolute;left:12px;right:12px;bottom:100%;margin-bottom:4px;z-index:10052;background:' + (isDark ? '#1e2430' : '#fff') + ';border:1px solid ' + borderCol + ';border-radius:6px;box-shadow:0 -4px 16px rgba(0,0,0,0.18);max-height:190px;overflow-y:auto;font-size:12px;"></div>' +
                '<div id="lnms-ai-drawer-quick" style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px;"></div>' +
                (AI_MODEL_CHOICES.length > 1
                    ? '<div style="margin-bottom:6px;"><select id="lnms-ai-drawer-model" style="width:100%;padding:4px 8px;border-radius:5px;border:1px solid ' + borderCol + ';background:' + (isDark ? '#111827' : '#fff') + ';color:inherit;font-size:11.5px;">' +
                      AI_MODEL_CHOICES.map(function (mc) { return '<option value="' + escapeHtml(mc.id) + '">' + escapeHtml(mc.label) + '</option>'; }).join('') +
                      '</select></div>'
                    : '') +
                '<form id="lnms-ai-drawer-form" style="display:flex;gap:6px;">' +
                    '<input type="text" id="lnms-ai-drawer-input" placeholder="Ask or type / for runbooks (/morning, /correlate, /audit)..." ' +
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
        const drawerModelEl = document.getElementById('lnms-ai-drawer-model');
        const drawerSlashEl = document.getElementById('lnms-ai-drawer-slash');

        let activeConvId = getActiveConvId() || null;
        let open = false;
        let busy = false;
        let historyOpen = false;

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

        function openDrawerPrintReport(title, items) {
            const win = window.open('', '_blank', 'width=960,height=780');
            if (!win) {
                alert('Please allow pop-ups in your browser to export as PDF.');
                return;
            }
            const nowStr = new Date().toLocaleString();
            const bodyHtml = items.map(function (m) {
                const roleLabel = m.role === 'user' ? 'Question' : 'LibreNMS AI Findings';
                const contentHtml = m.role === 'user' ? '<div style="font-weight:600;">' + escapeHtml(m.content) + '</div>' : renderMarkdown(m.content || '');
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
                        m.tools.map(function (t) { return '<code>' + escapeHtml(t.name) + '</code>'; }).join(', ') + '</div>';
                }
                return '<div style="margin-bottom:16px;padding:12px 14px;border-radius:8px;page-break-inside:avoid;' +
                    (m.role === 'user' ? 'background:#eef2ff;border-left:4px solid #4f46e5;' : 'background:#f9fafb;border:1px solid #e5e7eb;') + '">' +
                    '<div style="font-size:11px;font-weight:700;text-transform:uppercase;color:#4f46e5;margin-bottom:6px;">' + roleLabel + '</div>' +
                    contentHtml + imgsHtml + toolsHtml + '</div>';
            }).join('');

            win.document.write(
                '<!doctype html><html><head><meta charset="utf-8"><base href="' + escapeHtml(window.location.origin + '/') + '"><title>' + escapeHtml(title) + '</title>' +
                '<style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#111827;margin:28px 34px;line-height:1.5;font-size:13px;}' +
                'table{width:100%;border-collapse:collapse;margin:8px 0;font-size:12px;}th,td{border:1px solid #d1d5db;padding:6px 8px;text-align:left;}th{background:#f3f4f6;}' +
                'pre{background:#f3f4f6;padding:10px;border-radius:6px;font-size:11.5px;white-space:pre-wrap;}button[data-drawer-copy]{display:none !important;}' +
                '@media print{body{margin:12mm;}.no-print{display:none;}}</style></head><body>' +
                '<div style="border-bottom:2px solid #4f46e5;padding-bottom:10px;margin-bottom:18px;display:flex;justify-content:space-between;align-items:flex-end;">' +
                '<div><h1 style="margin:0;font-size:20px;color:#1e1b4b;">' + escapeHtml(title) + '</h1><div style="font-size:12px;color:#4b5563;">Generated by LibreNMS AI</div></div>' +
                '<div style="font-size:11px;color:#6b7280;text-align:right;">' + escapeHtml(nowStr) + '<br><button class="no-print" onclick="window.print()" style="margin-top:6px;padding:4px 10px;background:#4f46e5;color:#fff;border:none;border-radius:4px;cursor:pointer;">Save as PDF / Print</button></div></div>' +
                bodyHtml + '<script>setTimeout(function(){window.print();},250);<\/script></body></html>'
            );
            win.document.close();
        }

        function appendMsg(role, html, tools, images, rawContent) {
            const box = document.createElement('div');
            box.style.cssText = (role === 'user'
                ? 'flex-shrink:0;align-self:flex-end;background:#4f46e5;color:#fff;padding:8px 11px;border-radius:10px 10px 2px 10px;max-width:88%;word-break:break-word;'
                : 'flex-shrink:0;align-self:flex-start;background:' + (isDark ? '#272f3e' : '#f1f5f9') + ';padding:9px 11px;border-radius:10px 10px 10px 2px;max-width:96%;word-break:break-word;');
            if (images && images.length) {
                const imgWrap = document.createElement('div');
                imgWrap.className = 'ai-msg-images';
                imgWrap.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;align-items:flex-start;';
                images.forEach(function (img) {
                    const im = document.createElement('img');
                    im.src = img.data ? ('data:' + (img.mimeType || 'image/png') + ';base64,' + img.data) : (img.url || '');
                    im.alt = img.tool || 'LibreNMS Graph';
                    im.title = 'Click to toggle full size';
                    im.style.cssText = 'max-width:min(100%, 440px);max-height:210px;width:auto;height:auto;border-radius:6px;border:1px solid ' + borderCol + ';background:#fff;display:block;cursor:zoom-in;';
                    im.addEventListener('click', function (e) {
                        e.stopPropagation();
                        const expanded = im.dataset.expanded === '1';
                        im.dataset.expanded = expanded ? '0' : '1';
                        im.style.maxWidth = expanded ? 'min(100%, 440px)' : '100%';
                        im.style.maxHeight = expanded ? '210px' : 'none';
                        im.style.cursor = expanded ? 'zoom-in' : 'zoom-out';
                    });
                    imgWrap.appendChild(im);
                });
                box.appendChild(imgWrap);
            }

            const bodyEl = document.createElement('div');
            bodyEl.className = 'ai-msg-body';
            bodyEl.innerHTML = html;
            box.appendChild(bodyEl);

            if (tools && tools.length) {
                const det = document.createElement('details');
                det.style.cssText = 'margin-top:8px;font-size:11px;opacity:0.85;';
                det.innerHTML = '<summary style="cursor:pointer;font-weight:600;">Tools Used (' + tools.length + ')</summary>' +
                    '<div style="margin-top:4px;display:flex;flex-direction:column;gap:3px;">' +
                    tools.map(function (t) {
                        return '<div><code>' + escapeHtml(t.name) + '</code> (' + t.duration_ms + 'ms)' + (t.is_error ? ' <span style="color:#ef4444;">err</span>' : '') + '</div>';
                    }).join('') + '</div>';
                box.appendChild(det);
            }
            if (role === 'assistant' && rawContent) {
                const bar = document.createElement('div');
                bar.style.cssText = 'margin-top:8px;padding-top:5px;border-top:1px solid ' + borderCol + ';display:flex;gap:6px;flex-wrap:wrap;align-items:center;';
                const cBtn = document.createElement('button');
                cBtn.type = 'button';
                cBtn.textContent = 'Copy';
                cBtn.style.cssText = 'font-size:11px;padding:2px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';
                cBtn.addEventListener('click', function () {
                    navigator.clipboard.writeText(rawContent).then(function () {
                        cBtn.textContent = 'Copied!';
                        setTimeout(function () { cBtn.textContent = 'Copy'; }, 1400);
                    });
                });
                const pBtn = document.createElement('button');
                pBtn.type = 'button';
                pBtn.textContent = 'PDF';
                pBtn.style.cssText = 'font-size:11px;padding:2px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';
                pBtn.addEventListener('click', function () {
                    openDrawerPrintReport('LibreNMS AI — Answer Report', [{ role: 'assistant', content: rawContent, tools: tools || [], images: images || [] }]);
                });
                bar.appendChild(cBtn);
                bar.appendChild(pBtn);

                const btnStyle = 'font-size:11px;padding:2px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';

                if (tools && tools.length) {
                    const patBtn = document.createElement('button');
                    patBtn.type = 'button';
                    patBtn.style.cssText = btnStyle;
                    patBtn.title = 'Save this winning question -> tool sequence for future chats';
                    patBtn.innerHTML = '<i class="fa fa-thumbs-o-up"></i> Save Pattern';
                    patBtn.addEventListener('click', async function () {
                        patBtn.disabled = true;
                        patBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving…';
                        try {
                            const r = await fetch(@json(route('ai_plugin.knowledge.pattern.save')), {
                                method: 'POST',
                                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() },
                                body: JSON.stringify({
                                    question: (drawerLastPrompt || 'LibreNMS AI query').slice(0, 400),
                                    tools: tools.map(function (t) { return t.name; }),
                                    scope: 'personal'
                                })
                            });
                            if (r.ok) {
                                patBtn.innerHTML = '<i class="fa fa-check"></i> Saved!';
                                patBtn.style.background = '#16a34a';
                                patBtn.style.borderColor = '#16a34a';
                                patBtn.style.color = '#fff';
                            } else {
                                patBtn.innerHTML = '<i class="fa fa-exclamation-triangle"></i> Error';
                                patBtn.disabled = false;
                            }
                        } catch (e) {
                            patBtn.innerHTML = '<i class="fa fa-exclamation-triangle"></i> Error';
                            patBtn.disabled = false;
                        }
                    });
                    bar.appendChild(patBtn);
                }

                const remBtn = document.createElement('button');
                remBtn.type = 'button';
                remBtn.style.cssText = btnStyle;
                remBtn.title = 'Save a persistent memory/rule for future chats';
                remBtn.innerHTML = '<i class="fa fa-lightbulb-o"></i> Remember';
                remBtn.addEventListener('click', async function () {
                    const ruleText = window.prompt('Save to AI Memories (applied in future chats):', '');
                    if (!ruleText || ruleText.trim().length < 3) return;
                    remBtn.disabled = true;
                    remBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving…';
                    try {
                        const r = await fetch(@json(route('ai_plugin.knowledge.rule.save')), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() },
                            body: JSON.stringify({ text: ruleText.trim(), scope: 'personal', source: 'remember' })
                        });
                        if (r.ok) {
                            remBtn.innerHTML = '<i class="fa fa-check"></i> Remembered!';
                            remBtn.style.background = '#16a34a';
                            remBtn.style.borderColor = '#16a34a';
                            remBtn.style.color = '#fff';
                        } else {
                            remBtn.innerHTML = '<i class="fa fa-exclamation-triangle"></i> Error';
                        }
                        setTimeout(function () {
                            remBtn.innerHTML = '<i class="fa fa-lightbulb-o"></i> Remember';
                            remBtn.style.cssText = btnStyle;
                            remBtn.disabled = false;
                        }, 1800);
                    } catch (e) { remBtn.disabled = false; }
                });
                bar.appendChild(remBtn);

                const shBtn = document.createElement('button');
                shBtn.type = 'button';
                shBtn.style.cssText = btnStyle;
                shBtn.title = 'Create a read-only shareable team snapshot link';
                shBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
                shBtn.addEventListener('click', async function () {
                    shBtn.disabled = true;
                    shBtn.textContent = 'Sharing…';
                    try {
                        const r = await fetch(@json(route('ai_plugin.share.create')), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() },
                            body: JSON.stringify({
                                title: (drawerLastPrompt || 'LibreNMS AI Investigation').slice(0, 120),
                                question: drawerLastPrompt || '',
                                reply: rawContent,
                                tools_used: tools || [],
                                images: images || []
                            })
                        });
                        const d = await r.json();
                        if (r.ok && d.ok && d.url) {
                            if (navigator.clipboard && navigator.clipboard.writeText) {
                                navigator.clipboard.writeText(d.url).catch(function () {});
                            }
                            shBtn.innerHTML = '<i class="fa fa-check"></i> Copied';
                            const lk = document.createElement('a');
                            lk.href = d.url;
                            lk.target = '_blank';
                            lk.rel = 'noopener';
                            lk.style.cssText = 'font-size:11px;margin-left:2px;color:#38bdf8;';
                            lk.textContent = 'Open ↗';
                            bar.appendChild(lk);
                        } else {
                            shBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
                            shBtn.disabled = false;
                        }
                    } catch (e) {
                        shBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
                        shBtn.disabled = false;
                    }
                });
                bar.appendChild(shBtn);

                const sendDrawerFb = async function (rating, btnEl, otherBtn) {
                    let reason = '';
                    if (rating === 'down') {
                        const prompted = window.prompt('Optional: What could be improved in this answer? (Leave blank to skip)');
                        if (prompted === null) return;
                        reason = prompted.trim();
                    }
                    btnEl.disabled = true;
                    otherBtn.disabled = true;
                    try {
                        const res = await fetch(@json(route('ai_plugin.feedback.submit')), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() },
                            body: JSON.stringify({
                                rating: rating,
                                reason: reason,
                                model: drawerModelEl ? (drawerModelEl.value || 'default') : 'default',
                                steps: (tools || []).length
                            })
                        });
                        if (res.ok) {
                            const col = rating === 'up' ? '#16a34a' : '#d97706';
                            btnEl.style.background = col;
                            btnEl.style.borderColor = col;
                            btnEl.style.color = '#fff';
                            otherBtn.style.opacity = '0.4';
                        } else {
                            btnEl.disabled = false;
                            otherBtn.disabled = false;
                        }
                    } catch (e) {
                        btnEl.disabled = false;
                        otherBtn.disabled = false;
                    }
                };
                const fbUp = document.createElement('button');
                fbUp.type = 'button';
                fbUp.title = 'Helpful answer';
                fbUp.innerHTML = '<i class="fa fa-thumbs-up"></i>';
                fbUp.style.cssText = 'font-size:11px;padding:2px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';
                const fbDown = document.createElement('button');
                fbDown.type = 'button';
                fbDown.title = 'Needs improvement';
                fbDown.innerHTML = '<i class="fa fa-thumbs-down"></i>';
                fbDown.style.cssText = 'font-size:11px;padding:2px 7px;border-radius:4px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;';
                fbUp.addEventListener('click', function () { sendDrawerFb('up', fbUp, fbDown); });
                fbDown.addEventListener('click', function () { sendDrawerFb('down', fbDown, fbUp); });
                bar.appendChild(fbUp);
                bar.appendChild(fbDown);

                box.appendChild(bar);
            }
            msgsEl.appendChild(box);
            renderDrawerMermaid(box);
            msgsEl.scrollTop = msgsEl.scrollHeight;
            return box;
        }

        function streamDrawerMsg(rawMd, tools, images) {
            const box = appendMsg('assistant', '', tools, images, rawMd);
            const bodyDiv = box.querySelector('.ai-msg-body');
            if (!bodyDiv) return box;
            const extras = Array.from(box.children).filter(function (el) {
                return !el.classList.contains('ai-msg-body') && !el.classList.contains('ai-msg-images');
            });
            extras.forEach(function (el) { el.style.display = 'none'; });

            const text = String(rawMd || '');
            const total = text.length;
            if (total === 0) {
                extras.forEach(function (el) { el.style.display = ''; });
                msgsEl.scrollTop = msgsEl.scrollHeight;
                return box;
            }
            const step = Math.max(18, Math.min(75, Math.ceil(total / 85)));
            let pos = 0;
            let done = false;
            let userScrolled = false;

            function onUserScroll() {
                if (msgsEl.scrollHeight - msgsEl.scrollTop - msgsEl.clientHeight > 48) userScrolled = true;
            }
            msgsEl.addEventListener('wheel', onUserScroll, { passive: true });
            msgsEl.addEventListener('touchmove', onUserScroll, { passive: true });

            function finish() {
                if (done) return;
                done = true;
                msgsEl.removeEventListener('wheel', onUserScroll);
                msgsEl.removeEventListener('touchmove', onUserScroll);
                bodyDiv.innerHTML = renderMarkdown(text);
                renderDrawerMermaid(box);
                extras.forEach(function (el) { el.style.display = ''; });
                if (!userScrolled) msgsEl.scrollTop = msgsEl.scrollHeight;
            }

            box.addEventListener('click', function () { if (!done) finish(); }, { once: true });

            function tick() {
                if (done) return;
                pos = Math.min(total, pos + step);
                if (pos < total) {
                    const nextSp = text.indexOf(' ', pos);
                    if (nextSp !== -1 && nextSp - pos < 16) pos = nextSp + 1;
                }
                if (pos >= total) { finish(); return; }
                bodyDiv.innerHTML = renderMarkdown(text.slice(0, pos) + ' ▍');
                if (!userScrolled) msgsEl.scrollTop = msgsEl.scrollHeight;
                requestAnimationFrame(tick);
            }
            msgsEl.scrollTop = msgsEl.scrollHeight;
            requestAnimationFrame(tick);
            return box;
        }

        function copyTextSafe(txt) {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                return navigator.clipboard.writeText(txt).catch(function () { return copyFallback(txt); });
            }
            return Promise.resolve(copyFallback(txt));
        }
        function copyFallback(txt) {
            const ta = document.createElement('textarea');
            ta.value = txt;
            ta.setAttribute('readonly', '');
            ta.style.cssText = 'position:fixed;top:-9999px;left:-9999px;opacity:0;';
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch (e) {}
            document.body.removeChild(ta);
        }
        function flashBtnFeedback(btn, label, resetLabel) {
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
        if (!msgsEl.__lnmsCopyDelegated) {
            msgsEl.__lnmsCopyDelegated = true;
            msgsEl.addEventListener('click', function (ev) {
                const copyBtn = ev.target && ev.target.closest ? ev.target.closest('[data-drawer-copy]') : null;
                if (copyBtn) {
                    const wrap = copyBtn.closest('[data-code-wrap]') || copyBtn.parentElement;
                    const codeEl = wrap ? wrap.querySelector('code') : null;
                    if (!codeEl) return;
                    copyTextSafe(codeEl.textContent || '').then(function () {
                        flashBtnFeedback(copyBtn, '✓ Copied', 'Copy');
                    });
                    return;
                }
                const dlBtn = ev.target && ev.target.closest ? ev.target.closest('[data-drawer-dl]') : null;
                if (dlBtn) {
                    const wrap = dlBtn.closest('[data-code-wrap]') || dlBtn.parentElement;
                    const codeEl = wrap ? wrap.querySelector('code') : null;
                    if (!codeEl) return;
                    const lang = (dlBtn.getAttribute('data-lang') || '').toLowerCase();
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
                    flashBtnFeedback(dlBtn, '✓ Saved', 'Save');
                }
            });
        }

        function renderDrawerMermaid(container) {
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
            msgsEl.innerHTML = '';
            appendMsg('assistant', AI_IS_CONFIGURED
                ? 'Hi! Ask me anything about your LibreNMS alerts, devices, Graylog logs, Nautobot, Akvorado flows, Semaphore, or Oxidized configs.'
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
                    else appendMsg('assistant', renderMarkdown(m.content), m.tools || [], m.images || [], m.content);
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
                    title.textContent = (c.pinned ? '📌 ' : '') + (c.title || 'Untitled chat');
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
                            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() }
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

        async function streamQuestion(payload, onProgress) {
            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const res = await fetch(AI_CHAT_STREAM_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'text/event-stream',
                    'X-CSRF-TOKEN': getDrawerCsrf()
                },
                body: JSON.stringify(payload)
            });
            if (!res.ok || !res.body) {
                const fb = await fetch(AI_CHAT_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() },
                    body: JSON.stringify(payload)
                });
                return await fb.json();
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

        async function sendQuestion(text) {
            if (busy || !text.trim()) return;
            drawerLastPrompt = text.trim();
            if (!AI_IS_CONFIGURED) {
                appendMsg('assistant', 'LibreNMS AI is not configured yet. ' + (AI_IS_ADMIN ? '<a href="' + AI_SETTINGS_URL + '">Open Settings</a> to configure MCP & LLM.' : 'Ask an administrator to configure it.'));
                return;
            }
            busy = true;
            sendEl.disabled = true;
            inputEl.value = '';

            if (!activeConvId) msgsEl.innerHTML = '';
            appendMsg('user', escapeHtml(text));
            const thinking = appendMsg('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span class="ai-live-status" style="opacity:0.85;">Thinking…</span>');
            const statusSpan = thinking.querySelector('.ai-live-status');

            try {
                const data = await streamQuestion({
                    message: text,
                    conversation_id: activeConvId,
                    model_profile: drawerModelEl ? drawerModelEl.value : 'default',
                    context: detectPageContext()
                }, function (ev) {
                    if (statusSpan && ev.text) statusSpan.textContent = ev.text;
                });
                thinking.remove();
                if (!data || !data.ok) {
                    appendMsg('assistant', '<span style="color:#ef4444;">Error: ' + escapeHtml((data && data.error) || 'Request failed') + '</span>');
                } else {
                    if (data.conversation_id) {
                        activeConvId = data.conversation_id;
                        setActiveConvId(activeConvId);
                    }
                    const dBox = streamDrawerMsg(data.reply, data.tools_used || [], data.images || []);
                    if (data.followups && data.followups.length) {
                        const fuRow = document.createElement('div');
                        fuRow.style.cssText = 'display:flex;flex-wrap:wrap;gap:5px;margin-top:6px;flex-shrink:0;';
                        data.followups.forEach(function (q) {
                            const chip = document.createElement('button');
                            chip.type = 'button';
                            chip.style.cssText = 'font-size:11px;padding:3px 9px;border-radius:12px;border:1px solid ' + borderCol + ';background:transparent;color:inherit;cursor:pointer;text-align:left;';
                            chip.textContent = '→ ' + q;
                            chip.addEventListener('click', function () { sendQuestion(q); });
                            fuRow.appendChild(chip);
                        });
                        msgsEl.appendChild(fuRow);
                    }
                    if (data.pending_actions && data.pending_actions.length) {
                        data.pending_actions.forEach(function (act) {
                            const card = document.createElement('div');
                            card.style.cssText = 'flex-shrink:0;padding:9px 10px;border-radius:8px;border:1px solid #d97706;background:rgba(245,158,11,0.12);font-size:12px;';
                            card.innerHTML =
                                '<div style="font-weight:700;margin-bottom:4px;">Approval Required: <code>' + escapeHtml(act.tool) + '</code></div>' +
                                '<pre style="margin:4px 0 6px;padding:5px;font-size:11px;overflow:auto;max-height:110px;background:rgba(0,0,0,0.08);border-radius:4px;">' + escapeHtml(JSON.stringify(act.arguments || {}, null, 2)) + '</pre>' +
                                '<div style="display:flex;gap:6px;">' +
                                    '<button type="button" class="d-act-ok" style="padding:3px 9px;border:none;border-radius:4px;background:#16a34a;color:#fff;font-weight:600;cursor:pointer;">Approve &amp; Execute</button>' +
                                    '<button type="button" class="d-act-no" style="padding:3px 9px;border:1px solid ' + borderCol + ';border-radius:4px;background:transparent;color:inherit;cursor:pointer;">Cancel</button>' +
                                '</div>';
                            const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                            card.querySelector('.d-act-ok').addEventListener('click', async function () {
                                const r = await fetch(AI_ACTIONS_BASE + '/' + encodeURIComponent(act.id) + '/approve', {
                                    method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() }
                                });
                                const res = await r.json();
                                card.innerHTML = (r.ok && res.ok)
                                    ? '<strong style="color:#16a34a;">Executed ' + escapeHtml(act.tool) + '</strong><pre style="margin:4px 0 0;font-size:11px;overflow:auto;max-height:120px;">' + escapeHtml(res.output || 'Done') + '</pre>'
                                    : '<span style="color:#ef4444;">Failed: ' + escapeHtml(res.error || res.output || 'Error') + '</span>';
                            });
                            card.querySelector('.d-act-no').addEventListener('click', async function () {
                                await fetch(AI_ACTIONS_BASE + '/' + encodeURIComponent(act.id) + '/cancel', {
                                    method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': getDrawerCsrf() }
                                });
                                card.innerHTML = '<span style="opacity:0.7;">Cancelled <code>' + escapeHtml(act.tool) + '</code>.</span>';
                            });
                            msgsEl.appendChild(card);
                            msgsEl.scrollTop = msgsEl.scrollHeight;
                        });
                    }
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

        // Global keyboard shortcut: Alt+A or Ctrl+Shift+K toggles the AI Drawer from any LibreNMS page
        document.addEventListener('keydown', function (e) {
            if ((e.altKey && (e.key === 'a' || e.key === 'A')) || ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'K' || e.key === 'k'))) {
                e.preventDefault();
                setDrawerOpen(!open);
                if (open) setTimeout(function () { inputEl.focus(); }, 100);
            } else if (e.key === 'Escape' && open) {
                setDrawerOpen(false);
            }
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

        function expandDrawerSlash(raw) {
            const tr = raw.trim();
            if (!tr.startsWith('/')) return tr;
            const parts = tr.split(/\s+/);
            const cmd = parts[0].toLowerCase();
            const rest = parts.slice(1).join(' ');
            const hit = AI_RUNBOOKS.find(function (r) { return r.command.toLowerCase() === cmd; });
            if (!hit) return tr;
            return rest ? (hit.prompt + ' ' + rest) : hit.prompt;
        }

        inputEl.addEventListener('input', function () {
            const v = inputEl.value;
            if (!v.startsWith('/') || v.includes(' ')) {
                drawerSlashEl.style.display = 'none';
                return;
            }
            const nd = v.toLowerCase();
            const hits = AI_RUNBOOKS.filter(function (r) {
                return r.command.toLowerCase().startsWith(nd) || r.label.toLowerCase().includes(nd.slice(1));
            });
            if (!hits.length) { drawerSlashEl.style.display = 'none'; return; }
            drawerSlashEl.innerHTML = hits.map(function (r) {
                return '<div data-dcmd="' + escapeHtml(r.command) + '" style="padding:6px 9px;cursor:pointer;border-bottom:1px solid ' + borderCol + ';">' +
                    '<strong>' + escapeHtml(r.command) + '</strong> <span style="opacity:0.75;">— ' + escapeHtml(r.label) + '</span></div>';
            }).join('');
            drawerSlashEl.style.display = 'block';
            drawerSlashEl.querySelectorAll('[data-dcmd]').forEach(function (el) {
                el.addEventListener('click', function () {
                    const c = el.getAttribute('data-dcmd') || '';
                    drawerSlashEl.style.display = 'none';
                    if (c === '/trace' || c === '/rule' || c === '/audit') {
                        inputEl.value = c + ' ';
                        inputEl.focus();
                    } else {
                        sendQuestion(expandDrawerSlash(c));
                    }
                });
            });
        });

        formEl.addEventListener('submit', function (e) {
            e.preventDefault();
            drawerSlashEl.style.display = 'none';
            sendQuestion(expandDrawerSlash(inputEl.value));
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
