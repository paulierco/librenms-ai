@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
@php
    $devId = (int) ($device->device_id ?? 0);
    $devHost = (string) ($device->hostname ?? $device->sysName ?? ('Device #'.$devId));
    $devIp = (string) ($device->ip ?? '');
    $devOs = (string) ($device->os ?? '');
    $isConfigured = $isConfigured ?? ($data['isConfigured'] ?? false);
    $isAdmin = $isAdmin ?? ($data['isAdmin'] ?? false);
    $modelChoices = $modelChoices ?? ($data['modelChoices'] ?? []);
    $enabledBridges = $enabledBridges ?? ($data['enabledBridges'] ?? []);
@endphp
<div style="padding: 12px 4px 24px;">
    <div class="panel panel-default">
        <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
            <div>
                <strong><i class="fa fa-magic"></i> LibreNMS AI — {{ $devHost }}</strong>
                @if($devIp !== '')
                    <span class="label label-default" style="margin-left:6px;">{{ $devIp }}</span>
                @endif
                @if($devOs !== '')
                    <span class="label label-info" style="margin-left:4px;">{{ $devOs }}</span>
                @endif
                @foreach(($enabledBridges ?? []) as $bridgeLabel)
                    <span class="label label-success" style="margin-left:4px;">{{ $bridgeLabel }}</span>
                @endforeach
            </div>
            <div>
                <a href="{{ route('ai_plugin.index', ['device_id' => $devId]) }}" class="btn btn-default btn-xs">
                    <i class="fa fa-external-link"></i> Open Full Workspace
                </a>
                @if(!empty($isAdmin))
                    <a href="{{ route('ai_plugin.settings') }}" class="btn btn-default btn-xs">
                        <i class="fa fa-cog"></i> Settings
                    </a>
                @endif
            </div>
        </div>

        <div class="panel-body">
            @if(empty($isConfigured))
                <div class="alert alert-warning" style="margin-bottom:0;">
                    LibreNMS AI is not configured yet.
                    @if(!empty($isAdmin))
                        <a href="{{ route('ai_plugin.settings') }}" class="alert-link">Open AI Settings</a>.
                    @endif
                </div>
            @else
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-bottom:12px;">
                    <button type="button" class="btn btn-success btn-xs ai-dev-action" data-prompt="Autonomously diagnose {{ $devHost }} (device_id={{ $devId }}) from top to bottom without asking me any questions. Walk through ALL available details to find if anything is wrong or degraded: 1) Device status, uptime, availability & recent outages, 2) Active alerts & recent eventlogs/syslogs, 3) CPU, memory, temperature, PSU/fan & optical/hardware sensors, 4) Interface status, port errors/discards, high utilization or flapping links, 5) BGP/OSPF/routing & LLDP neighbor health, 6) Graylog error logs, Oxidized backup/recent config diffs, Nautobot drift & Akvorado flow anomalies (if those plugins are enabled), and 7) Any relevant known issues in the indexed Vendor Manual/Release Notes Library. Start with a bold **Verdict** (Healthy / Warnings / Issues Found), then list findings ranked by severity with concrete evidence and recommended fixes, plus a brief checklist of what was checked and looks normal.">
                        <i class="fa fa-heartbeat"></i> Diagnose
                    </button>
                    <button type="button" class="btn btn-primary btn-xs ai-dev-action" data-prompt="Run a full cross-plugin health triage for {{ $devHost }} (device_id={{ $devId }}). Correlate active LibreNMS alerts, recent eventlogs/syslogs, Graylog errors (if available), Nautobot Source-of-Truth & drift (if available), Akvorado flow traffic (if available), and Oxidized backup status. Use a concise Markdown summary table.">
                        <i class="fa fa-stethoscope"></i> Full Cross-Plugin Triage
                    </button>
                    <button type="button" class="btn btn-warning btn-xs ai-dev-action" data-prompt="Fetch the Oxidized configuration for {{ $devHost }} (device_id={{ $devId }}) and perform a read-only security & hardening audit: flag Telnet, weak SNMP communities, missing NTP/syslog/AAA, overly permissive VTY/management access, or risky defaults. Summarize findings in a table with severity and remediation commands.">
                        <i class="fa fa-shield"></i> Oxidized Security Audit
                    </button>
                    <button type="button" class="btn btn-info btn-xs ai-dev-action" data-prompt="Check Graylog logs and LibreNMS eventlogs/syslogs for {{ $devHost }} (device_id={{ $devId }}) over the last 6 hours. Highlight errors, warnings, link flaps, auth failures, or routing events.">
                        <i class="fa fa-file-text-o"></i> Graylog &amp; Log Errors
                    </button>
                    <button type="button" class="btn btn-default btn-xs ai-dev-action" data-prompt="Inspect interfaces, port errors/discards, BGP/OSPF neighbors, and hardware sensors for {{ $devHost }} (device_id={{ $devId }}). Flag anything degraded or abnormal.">
                        <i class="fa fa-sitemap"></i> Ports, Routing &amp; Sensors
                    </button>
                    <button type="button" class="btn btn-default btn-xs ai-dev-action" data-prompt="Check Nautobot details (site, rack, cables, circuits, custom fields, drift) and Akvorado top talkers for {{ $devHost }} (device_id={{ $devId }}).">
                        <i class="fa fa-database"></i> Nautobot &amp; Flows
                    </button>
                    <button type="button" class="btn btn-default btn-xs ai-dev-action" data-prompt="Query LibreNMS LLDP/CDP neighbors and links for {{ $devHost }} (device_id={{ $devId }}) and draw a clean ```mermaid flowchart LR``` topology diagram showing connected devices, interface labels, and blast radius if {{ $devHost }} goes down.">
                        <i class="fa fa-share-alt"></i> Topology Map
                    </button>
                    <button type="button" class="btn btn-default btn-xs ai-dev-action" data-prompt="Run a pre-upgrade readiness check for {{ $devHost }} (device_id={{ $devId }}): inspect current OS/firmware/hardware and Oxidized active features, then search the indexed Vendor Manuals & Release Notes Library (knowledge_search_manuals) for known issues, deprecated commands, and upgrade caveats.">
                        <i class="fa fa-arrow-circle-up"></i> Upgrade Check
                    </button>
                </div>

                <div id="ai-dev-messages" style="min-height:220px;max-height:520px;overflow-y:auto;padding:12px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;display:flex;flex-direction:column;gap:10px;margin-bottom:10px;">
                    <div class="text-muted" style="font-size:12px;">Click a diagnostic button above or ask any question about <strong>{{ $devHost }}</strong>.</div>
                </div>

                <form id="ai-dev-form" style="display:flex;gap:8px;align-items:center;">
                    @if(count($modelChoices ?? []) > 1)
                        <select id="ai-dev-model" class="form-control input-sm" style="width:auto;max-width:190px;" title="Select LLM Model">
                            @foreach($modelChoices as $mc)
                                <option value="{{ $mc['id'] }}">{{ $mc['label'] }}</option>
                            @endforeach
                        </select>
                    @endif
                    <input type="text" id="ai-dev-input" class="form-control input-sm" placeholder="Ask about {{ $devHost }} (alerts, Oxidized config, Graylog, Nautobot, ports)..." autocomplete="off">
                    <button type="submit" id="ai-dev-submit" class="btn btn-primary btn-sm">
                        <i class="fa fa-paper-plane"></i> Ask
                    </button>
                </form>
            @endif
        </div>
    </div>
</div>

@if(!empty($isConfigured))
<script>
(function () {
    const STREAM_URL = @json(route('ai_plugin.chat.stream'));
    const CHAT_URL = @json(route('ai_plugin.chat'));
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    const DEV_CTX = { device_id: @json($devId), page_path: window.location.pathname };

    const msgsEl = document.getElementById('ai-dev-messages');
    const formEl = document.getElementById('ai-dev-form');
    const inputEl = document.getElementById('ai-dev-input');
    const submitEl = document.getElementById('ai-dev-submit');
    const modelEl = document.getElementById('ai-dev-model');
    let convId = null;
    let busy = false;

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function inlineFmt(s) {
        return esc(s)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/\*([^*]+)\*/g, '<em>$1</em>');
    }

    function renderMd(md) {
        const src = String(md || '').replace(/\r\n/g, '\n');
        const cbs = [];
        const ph = src.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, l, c) {
            cbs.push({ lang: (l || '').toLowerCase(), code: c });
            return '\n@@CB_' + (cbs.length - 1) + '@@\n';
        });
        const lines = ph.split('\n');
        const out = [];
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            const m = line.trim().match(/^@@CB_(\d+)@@$/);
            if (m) {
                const block = cbs[parseInt(m[1], 10)];
                if (block.lang === 'mermaid') {
                    out.push('<div class="lnms-ai-mermaid-wrap" style="margin:8px 0;padding:10px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;background:rgba(255,255,255,0.92);overflow-x:auto;"><div class="mermaid">' + esc(block.code.trim()) + '</div></div>');
                } else {
                    out.push('<pre style="padding:8px 10px;border-radius:6px;overflow-x:auto;font-size:12px;margin:6px 0;"><code>' + esc(block.code) + '</code></pre>');
                }
                i++; continue;
            }
            if (line.trim().startsWith('|') && i + 1 < lines.length && /^\s*\|?[\s:-]+\|[\s|:-]*$/.test(lines[i + 1])) {
                const pr = function (r) { return r.trim().replace(/^\|/, '').replace(/\|$/, '').split('|').map(function (c) { return c.trim(); }); };
                const hdr = pr(line);
                i += 2;
                const rows = [];
                while (i < lines.length && lines[i].trim().startsWith('|')) { rows.push(pr(lines[i])); i++; }
                let t = '<div style="overflow-x:auto;margin:6px 0;"><table class="table table-bordered table-condensed" style="font-size:12px;margin:0;"><thead><tr>';
                hdr.forEach(function (h) { t += '<th>' + inlineFmt(h) + '</th>'; });
                t += '</tr></thead><tbody>';
                rows.forEach(function (r) { t += '<tr>'; for (let c = 0; c < hdr.length; c++) t += '<td>' + inlineFmt(r[c] || '') + '</td>'; t += '</tr>'; });
                out.push(t + '</tbody></table></div>');
                continue;
            }
            if (/^#{1,3}\s+/.test(line)) { out.push('<h5 style="margin:8px 0 4px;font-weight:700;">' + inlineFmt(line.replace(/^#{1,3}\s+/, '')) + '</h5>'); i++; continue; }
            if (/^\s*[-*]\s+/.test(line)) {
                const items = [];
                while (i < lines.length && /^\s*[-*]\s+/.test(lines[i])) { items.push('<li>' + inlineFmt(lines[i].replace(/^\s*[-*]\s+/, '')) + '</li>'); i++; }
                out.push('<ul style="margin:4px 0;padding-left:18px;">' + items.join('') + '</ul>');
                continue;
            }
            out.push(line.trim() === '' ? '<div style="height:5px;"></div>' : '<div>' + inlineFmt(line) + '</div>');
            i++;
        }
        return out.join('');
    }

    function addBubble(role, html, tools, raw) {
        const w = document.createElement('div');
        w.style.cssText = 'display:flex;flex-direction:column;flex-shrink:0;width:100%;align-items:' + (role === 'user' ? 'flex-end' : 'flex-start') + ';';
        const c = document.createElement('div');
        c.style.cssText = role === 'user'
            ? 'background:#4f46e5;color:#fff;padding:8px 12px;border-radius:10px 10px 2px 10px;max-width:82%;word-break:break-word;'
            : 'background:rgba(128,128,128,0.08);padding:10px 12px;border-radius:10px 10px 10px 2px;max-width:96%;word-break:break-word;';
        c.innerHTML = html;
        if (tools && tools.length) {
            const d = document.createElement('details');
            d.style.cssText = 'margin-top:8px;font-size:11px;opacity:0.85;';
            d.innerHTML = '<summary style="cursor:pointer;font-weight:600;">Tools Used (' + tools.length + ')</summary>' +
                tools.map(function (t) { return '<div><code>' + esc(t.name) + '</code> (' + t.duration_ms + 'ms)</div>'; }).join('');
            c.appendChild(d);
        }
        if (role === 'assistant' && raw) {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-default btn-xs';
            b.style.marginTop = '8px';
            b.innerHTML = '<i class="fa fa-copy"></i> Copy';
            b.addEventListener('click', function () {
                navigator.clipboard.writeText(raw).then(function () {
                    b.innerHTML = '<i class="fa fa-check"></i> Copied!';
                    setTimeout(function () { b.innerHTML = '<i class="fa fa-copy"></i> Copy'; }, 1400);
                });
            });
            c.appendChild(b);
        }
        w.appendChild(c);
        msgsEl.appendChild(w);
        renderMermaidIn(c);
        msgsEl.scrollTop = msgsEl.scrollHeight;
        return w;
    }

    function renderMermaidIn(container) {
        const nodes = container.querySelectorAll('.mermaid:not([data-processed])');
        if (!nodes.length) return;
        const run = function () {
            if (!window.mermaid) return;
            try {
                if (!window.__lnmsAiMermaidInit) {
                    window.mermaid.initialize({ startOnLoad: false, theme: 'default', securityLevel: 'strict' });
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

    async function askDevice(text) {
        if (busy || !text.trim()) return;
        busy = true;
        submitEl.disabled = true;
        inputEl.value = '';
        if (!convId) msgsEl.innerHTML = '';
        addBubble('user', esc(text));
        const loading = addBubble('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span class="dev-st">Thinking…</span>');
        const st = loading.querySelector('.dev-st');

        const payload = {
            message: text,
            conversation_id: convId,
            model_profile: modelEl ? modelEl.value : 'default',
            context: DEV_CTX
        };

        try {
            const res = await fetch(STREAM_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'text/event-stream', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify(payload)
            });
            let finalData = null;
            if (res.ok && res.body) {
                const reader = res.body.getReader();
                const dec = new TextDecoder();
                let buf = '';
                while (true) {
                    const ch = await reader.read();
                    if (ch.done) break;
                    buf += dec.decode(ch.value, { stream: true });
                    const parts = buf.split('\n\n');
                    buf = parts.pop() || '';
                    for (const p of parts) {
                        let ev = 'message', ds = '';
                        p.split('\n').forEach(function (ln) {
                            if (ln.startsWith('event:')) ev = ln.slice(6).trim();
                            else if (ln.startsWith('data:')) ds += ln.slice(5).trim();
                        });
                        if (!ds) continue;
                        try {
                            const o = JSON.parse(ds);
                            if (ev === 'progress' && st && o.text) st.textContent = o.text;
                            else if (ev === 'done') finalData = o;
                            else if (ev === 'error') finalData = { ok: false, error: o.error };
                        } catch (e) {}
                    }
                }
            } else {
                const fb = await fetch(CHAT_URL, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                    body: JSON.stringify(payload)
                });
                finalData = await fb.json();
            }
            loading.remove();
            if (!finalData || !finalData.ok) {
                addBubble('assistant', '<span class="text-danger">Error: ' + esc((finalData && finalData.error) || 'Failed') + '</span>');
            } else {
                if (finalData.conversation_id) convId = finalData.conversation_id;
                addBubble('assistant', renderMd(finalData.reply), finalData.tools_used || [], finalData.reply);
            }
        } catch (err) {
            loading.remove();
            addBubble('assistant', '<span class="text-danger">Network error: ' + esc(err.message) + '</span>');
        } finally {
            busy = false;
            submitEl.disabled = false;
            inputEl.focus();
        }
    }

    formEl.addEventListener('submit', function (e) { e.preventDefault(); askDevice(inputEl.value); });
    document.querySelectorAll('.ai-dev-action').forEach(function (btn) {
        btn.addEventListener('click', function () { askDevice(btn.getAttribute('data-prompt') || ''); });
    });
})();
</script>
@endif
</x-device.page>
@endsection
