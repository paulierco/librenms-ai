@php
    $pId = (int) ($port->port_id ?? 0);
    $dId = (int) ($port->device_id ?? ($device->device_id ?? 0));
    $pName = (string) ($port->ifName ?: ($port->ifDescr ?: ('Port #'.$pId)));
    $pAlias = (string) ($port->ifAlias ?? '');
    $dHost = (string) ($device->hostname ?? $device->sysName ?? ('Device #'.$dId));
@endphp
<div class="panel panel-default" style="margin-top:10px;">
    <div class="panel-heading" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <div>
            <strong><i class="fa fa-magic"></i> LibreNMS AI — {{ $dHost }} : {{ $pName }}</strong>
            @if($pAlias !== '')
                <span class="label label-default" style="margin-left:6px;">{{ $pAlias }}</span>
            @endif
            <span class="label label-info" style="margin-left:4px;">port_id {{ $pId }}</span>
        </div>
        <div>
            <a href="{{ route('ai_plugin.index', ['device_id' => $dId, 'port_id' => $pId]) }}" class="btn btn-default btn-xs">
                <i class="fa fa-external-link"></i> Open Full Workspace
            </a>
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
                <button type="button" class="btn btn-success btn-xs ai-port-action" data-prompt="Diagnose port {{ $pName }} (port_id={{ $pId }}) on {{ $dHost }} (device_id={{ $dId }}) without asking me any questions. Render 24h port_bits and port_errors RRD graphs, check port counters/errors/speed/duplex, optical DDM sensors, NAC/FDB/ARP connected clients, LLDP neighbor, recent eventlogs/Graylog, and Oxidized interface config. Lead with a bold Verdict and concrete findings.">
                    <i class="fa fa-heartbeat"></i> Diagnose Port
                </button>
                <button type="button" class="btn btn-primary btn-xs ai-port-action" data-prompt="Render the 24h port_bits and port_errors RRD graphs for port {{ $pName }} (port_id={{ $pId }}) on {{ $dHost }} (device_id={{ $dId }}) and summarize traffic rates, utilization, and error trends.">
                    <i class="fa fa-area-chart"></i> 24h Traffic &amp; Errors
                </button>
                <button type="button" class="btn btn-info btn-xs ai-port-action" data-prompt="Identify what is connected to port {{ $pName }} (port_id={{ $pId }}) on {{ $dHost }} (device_id={{ $dId }}): check nac_list, fdb_search, arp_search, and links_list (LLDP/CDP).">
                    <i class="fa fa-plug"></i> Connected Client (NAC/FDB/LLDP)
                </button>
                <button type="button" class="btn btn-default btn-xs ai-port-action" data-prompt="Fetch the Oxidized running config for {{ $dHost }} (device_id={{ $dId }}) and extract the exact configuration stanza for interface {{ $pName }}, flagging any speed/duplex, VLAN, PoE, STP, or security anomalies.">
                    <i class="fa fa-file-code-o"></i> Oxidized Port Config
                </button>
            </div>

            <div id="ai-port-messages" style="min-height:200px;max-height:520px;overflow-y:auto;padding:12px;border:1px solid rgba(128,128,128,0.25);border-radius:6px;display:flex;flex-direction:column;gap:10px;margin-bottom:10px;">
                <div class="text-muted" style="font-size:12px;">Click a diagnostic button above or ask any question about <strong>{{ $dHost }} : {{ $pName }}</strong>.</div>
            </div>

            <form id="ai-port-form" style="display:flex;gap:8px;align-items:center;">
                @if(count($modelChoices ?? []) > 1)
                    <select id="ai-port-model" class="form-control input-sm" style="width:auto;max-width:190px;" title="Select LLM Model">
                        @foreach($modelChoices as $mc)
                            <option value="{{ $mc['id'] }}">{{ $mc['label'] }}</option>
                        @endforeach
                    </select>
                @endif
                <input type="text" id="ai-port-input" class="form-control input-sm" placeholder="Ask about {{ $pName }} (errors, NAC client, traffic, optical dBm, Oxidized config)..." autocomplete="off">
                <button type="submit" id="ai-port-submit" class="btn btn-primary btn-sm">
                    <i class="fa fa-paper-plane"></i> Ask
                </button>
            </form>
        @endif
    </div>
</div>

@if(!empty($isConfigured))
<script>
(function () {
    const STREAM_URL = @json(route('ai_plugin.chat.stream'));
    const CHAT_URL = @json(route('ai_plugin.chat'));
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    const PORT_CTX = { device_id: @json($dId), port_id: @json($pId), page_path: window.location.pathname };

    const msgsEl = document.getElementById('ai-port-messages');
    const formEl = document.getElementById('ai-port-form');
    const inputEl = document.getElementById('ai-port-input');
    const submitEl = document.getElementById('ai-port-submit');
    const modelEl = document.getElementById('ai-port-model');
    let convId = null;
    let busy = false;
    let lastAskedPrompt = '';

    function esc(s) {
        return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function inlineFmt(s) {
        return esc(s)
            .replace(/\[([^\]]+)\]\(((?:\/|https?:\/\/)[^)\s]+)\)/g, '<a href="$2" target="_blank" rel="noopener noreferrer" style="text-decoration:underline;">$1</a>')
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/\*([^*]+)\*/g, '<em>$1</em>');
    }

    function renderMd(md) {
        const src = String(md || '').replace(/\r\n/g, '\n');
        const cbs = [];
        const ph = src.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_, l, c) {
            cbs.push({ lang: (l || '').toLowerCase(), code: c });
            return '\n%%PCB_' + (cbs.length - 1) + '%%\n';
        });
        const lines = ph.split('\n');
        const out = [];
        let i = 0;
        while (i < lines.length) {
            const line = lines[i];
            const m = line.trim().match(/^%%PCB_(\d+)%%$/);
            if (m) {
                const block = cbs[parseInt(m[1], 10)];
                out.push('<pre style="padding:8px 10px;border-radius:6px;overflow-x:auto;font-size:12px;margin:6px 0;"><code>' + esc(block.code) + '</code></pre>');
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

    function addBubble(role, html, tools, raw, images, followups) {
        const w = document.createElement('div');
        w.style.cssText = 'display:flex;flex-direction:column;flex-shrink:0;width:100%;align-items:' + (role === 'user' ? 'flex-end' : 'flex-start') + ';';
        const c = document.createElement('div');
        c.style.cssText = role === 'user'
            ? 'background:#4f46e5;color:#fff;padding:8px 12px;border-radius:10px 10px 2px 10px;max-width:82%;word-break:break-word;'
            : 'background:rgba(128,128,128,0.08);padding:10px 12px;border-radius:10px 10px 10px 2px;max-width:96%;word-break:break-word;';
        if (images && images.length) {
            const imgWrap = document.createElement('div');
            imgWrap.className = 'ai-msg-images';
            imgWrap.style.cssText = 'display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;align-items:flex-start;';
            images.forEach(function (img) {
                const im = document.createElement('img');
                im.src = img.data ? ('data:' + (img.mimeType || 'image/png') + ';base64,' + img.data) : (img.url || '');
                im.alt = img.tool || 'LibreNMS RRD Graph';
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
            c.appendChild(imgWrap);
        }
        const body = document.createElement('div');
        body.className = 'ai-msg-body';
        body.innerHTML = html;
        c.appendChild(body);
        if (tools && tools.length) {
            const d = document.createElement('details');
            d.style.cssText = 'margin-top:8px;font-size:11px;opacity:0.85;';
            d.innerHTML = '<summary style="cursor:pointer;font-weight:600;">Tools Used (' + tools.length + ')</summary>' +
                tools.map(function (t) { return '<div><code>' + esc(t.name) + '</code> (' + t.duration_ms + 'ms)</div>'; }).join('');
            c.appendChild(d);
        }
        if (followups && followups.length) {
            const fu = document.createElement('div');
            fu.style.cssText = 'margin-top:8px;display:flex;flex-wrap:wrap;gap:6px;';
            followups.forEach(function (q) {
                const chip = document.createElement('button');
                chip.type = 'button';
                chip.className = 'btn btn-default btn-xs';
                chip.style.borderRadius = '12px';
                chip.innerHTML = '<i class="fa fa-angle-right"></i> ' + esc(q);
                chip.addEventListener('click', function () { askPort(q); });
                fu.appendChild(chip);
            });
            c.appendChild(fu);
        }
        if (role === 'assistant' && raw) {
            const bar = document.createElement('div');
            bar.style.cssText = 'display:flex;gap:6px;flex-wrap:wrap;margin-top:8px;align-items:center;';

            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-default btn-xs';
            b.innerHTML = '<i class="fa fa-copy"></i> Copy';
            b.addEventListener('click', function () {
                navigator.clipboard.writeText(raw).then(function () {
                    b.innerHTML = '<i class="fa fa-check"></i> Copied!';
                    setTimeout(function () { b.innerHTML = '<i class="fa fa-copy"></i> Copy'; }, 1400);
                });
            });
            bar.appendChild(b);

            const pdfBtn = document.createElement('button');
            pdfBtn.type = 'button';
            pdfBtn.className = 'btn btn-default btn-xs';
            pdfBtn.title = 'Print or Save this investigation as PDF';
            pdfBtn.innerHTML = '<i class="fa fa-file-pdf-o"></i> PDF';
            pdfBtn.addEventListener('click', function () {
                const win = window.open('', '_blank', 'width=960,height=780');
                if (!win) return;
                const imgHtml = (images || []).map(function (im) {
                    const src = im.data ? ('data:' + (im.mimeType || 'image/png') + ';base64,' + im.data) : (im.url || '');
                    return src ? '<img src="' + src + '" style="max-width:48%;margin:4px;border:1px solid #ddd;">' : '';
                }).join('');
                win.document.write('<!doctype html><html><head><title>LibreNMS AI — Port Investigation</title>' +
                    '<style>body{font-family:system-ui,-apple-system,sans-serif;padding:24px;color:#111;line-height:1.5;max-width:900px;margin:0 auto;}pre{background:#f5f5f5;padding:10px;border-radius:4px;overflow-x:auto;}code{background:#f0f0f0;padding:1px 4px;border-radius:3px;}table{border-collapse:collapse;width:100%;margin:10px 0;}th,td{border:1px solid #ccc;padding:5px 8px;font-size:12px;text-align:left;}h1,h2,h3{margin-top:16px;}</style></head><body>' +
                    '<h2 style="margin-top:0;">LibreNMS AI — Port Investigation</h2>' +
                    '<div style="font-size:12px;color:#666;margin-bottom:14px;">Generated ' + esc(new Date().toLocaleString()) + '</div>' +
                    (imgHtml ? '<div style="margin-bottom:12px;">' + imgHtml + '</div>' : '') +
                    body.innerHTML + '</body></html>');
                win.document.close();
                setTimeout(function () { win.focus(); win.print(); }, 250);
            });
            bar.appendChild(pdfBtn);

            const mdBtn = document.createElement('button');
            mdBtn.type = 'button';
            mdBtn.className = 'btn btn-default btn-xs';
            mdBtn.title = 'Download as Markdown (.md)';
            mdBtn.innerHTML = '<i class="fa fa-download"></i> .md';
            mdBtn.addEventListener('click', function () {
                const blob = new Blob(['# LibreNMS AI — Port Investigation\n\n' + raw + '\n'], { type: 'text/markdown;charset=utf-8' });
                const a = document.createElement('a');
                a.href = URL.createObjectURL(blob);
                a.download = 'librenms-ai-port-' + String(PORT_CTX.port_id || 'report') + '.md';
                a.click();
                setTimeout(function () { URL.revokeObjectURL(a.href); }, 1000);
            });
            bar.appendChild(mdBtn);

            if (tools && tools.length) {
                const patBtn = document.createElement('button');
                patBtn.type = 'button';
                patBtn.className = 'btn btn-default btn-xs';
                patBtn.title = 'Save this winning question -> tool sequence for future chats';
                patBtn.innerHTML = '<i class="fa fa-thumbs-o-up"></i> Save Pattern';
                patBtn.addEventListener('click', async function () {
                    patBtn.disabled = true;
                    try {
                        const r = await fetch(@json(route('ai_plugin.knowledge.pattern.save')), {
                            method: 'POST',
                            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                            body: JSON.stringify({
                                question: (lastAskedPrompt || 'Port investigation').slice(0, 400),
                                tools: tools.map(function (t) { return t.name; }),
                                scope: 'personal'
                            })
                        });
                        patBtn.innerHTML = r.ok ? '<i class="fa fa-check text-success"></i> Saved!' : '<i class="fa fa-thumbs-o-up"></i> Save Pattern';
                        if (!r.ok) patBtn.disabled = false;
                    } catch (e) { patBtn.disabled = false; }
                });
                bar.appendChild(patBtn);
            }

            const remBtn = document.createElement('button');
            remBtn.type = 'button';
            remBtn.className = 'btn btn-default btn-xs';
            remBtn.title = 'Save a persistent memory/rule for future chats';
            remBtn.innerHTML = '<i class="fa fa-lightbulb-o"></i> Remember';
            remBtn.addEventListener('click', async function () {
                const ruleText = window.prompt('Save to AI Memories (applied in future chats):', '');
                if (!ruleText || ruleText.trim().length < 3) return;
                remBtn.disabled = true;
                try {
                    const r = await fetch(@json(route('ai_plugin.knowledge.rule.save')), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                        body: JSON.stringify({ text: ruleText.trim(), scope: 'personal', source: 'remember' })
                    });
                    remBtn.innerHTML = r.ok ? '<i class="fa fa-check text-success"></i> Remembered!' : '<i class="fa fa-lightbulb-o"></i> Remember';
                    setTimeout(function () { remBtn.innerHTML = '<i class="fa fa-lightbulb-o"></i> Remember'; remBtn.disabled = false; }, 1600);
                } catch (e) { remBtn.disabled = false; }
            });
            bar.appendChild(remBtn);

            const shBtn = document.createElement('button');
            shBtn.type = 'button';
            shBtn.className = 'btn btn-default btn-xs';
            shBtn.title = 'Create a read-only shareable team snapshot link';
            shBtn.innerHTML = '<i class="fa fa-share-alt"></i> Share';
            shBtn.addEventListener('click', async function () {
                shBtn.disabled = true;
                shBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Sharing…';
                try {
                    const res = await fetch(@json(route('ai_plugin.share.create')), {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                        body: JSON.stringify({
                            title: 'Port #' + String(PORT_CTX.port_id || '') + ' — AI Investigation',
                            question: lastAskedPrompt,
                            reply: raw,
                            tools_used: tools || [],
                            images: images || []
                        })
                    });
                    const d = await res.json();
                    if (res.ok && d.ok && d.url) {
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(d.url).catch(function () {});
                        }
                        shBtn.innerHTML = '<i class="fa fa-check text-success"></i> Link Copied';
                        const lk = document.createElement('a');
                        lk.href = d.url;
                        lk.target = '_blank';
                        lk.rel = 'noopener';
                        lk.className = 'btn btn-link btn-xs';
                        lk.style.padding = '0 4px';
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

            const sendPortFb = async function (rating, btnEl, otherBtn) {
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
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                        body: JSON.stringify({
                            rating: rating,
                            reason: reason,
                            model: modelEl ? (modelEl.value || 'default') : 'default',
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
            fbUp.addEventListener('click', function () { sendPortFb('up', fbUp, fbDown); });
            fbDown.addEventListener('click', function () { sendPortFb('down', fbDown, fbUp); });
            bar.appendChild(fbUp);
            bar.appendChild(fbDown);

            c.appendChild(bar);
        }
        w.appendChild(c);
        msgsEl.appendChild(w);
        msgsEl.scrollTop = msgsEl.scrollHeight;
        return w;
    }

    async function askPort(text) {
        if (busy || !text.trim()) return;
        lastAskedPrompt = text.trim();
        busy = true;
        submitEl.disabled = true;
        inputEl.value = '';
        if (!convId) msgsEl.innerHTML = '';
        addBubble('user', esc(text));
        const loading = addBubble('assistant', '<span class="lnms-ai-dots"><span></span><span></span><span></span></span><span class="port-st">Thinking…</span>');
        const st = loading.querySelector('.port-st');

        const payload = {
            message: text,
            conversation_id: convId,
            model_profile: modelEl ? modelEl.value : 'default',
            context: PORT_CTX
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
                addBubble('assistant', renderMd(finalData.reply), finalData.tools_used || [], finalData.reply, finalData.images || [], finalData.followups || []);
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

    formEl.addEventListener('submit', function (e) { e.preventDefault(); askPort(inputEl.value); });
    document.querySelectorAll('.ai-port-action').forEach(function (btn) {
        btn.addEventListener('click', function () { askPort(btn.getAttribute('data-prompt') || ''); });
    });
})();
</script>
@endif
