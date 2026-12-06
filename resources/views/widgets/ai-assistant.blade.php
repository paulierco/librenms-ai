@php
    $wid = $widgetId ?? 'aiw_default';
@endphp
<div id="{{ $wid }}" style="padding:4px 2px;font-size:12px;">
    @if(empty($canUse))
        <div class="text-muted">You do not have permission to use LibreNMS AI.</div>
    @elseif(empty($isConfigured))
        <div class="alert alert-warning" style="margin-bottom:0;padding:8px 10px;">
            LibreNMS AI is not configured yet.
            @if(!empty($isAdmin))
                <a href="{{ route('ai_plugin.settings') }}" class="alert-link">Open AI Settings</a>.
            @endif
        </div>
    @else
        <div style="display:flex;flex-wrap:wrap;gap:5px;margin-bottom:8px;align-items:center;">
            <button type="button" class="btn btn-primary btn-xs ai-w-quick" data-prompt="Generate a concise Morning NOC Briefing: active critical alerts, down devices, and top issues right now.">
                <i class="fa fa-sun-o"></i> Morning Brief
            </button>
            <button type="button" class="btn btn-warning btn-xs ai-w-quick" data-prompt="Correlate all active LibreNMS alerts right now and group them by likely common root cause.">
                <i class="fa fa-bolt"></i> Correlate Alerts
            </button>
            @if(!empty($isAdmin))
                <button type="button" class="btn btn-info btn-xs ai-w-quick" data-prompt="Run a quick LibreNMS self-health check (self_poller_health and self_mysql_diagnostics) and flag any slow pollers or DB pressure.">
                    <i class="fa fa-heartbeat"></i> Self-Health
                </button>
            @endif
            <a href="{{ route('ai_plugin.index') }}" class="btn btn-default btn-xs" style="margin-left:auto;">
                <i class="fa fa-external-link"></i> Workspace
            </a>
        </div>

        <form class="ai-w-form" style="display:flex;gap:6px;margin-bottom:8px;">
            <input type="text" class="form-control input-sm ai-w-input" placeholder="Ask LibreNMS AI (alerts, devices, Oxidized, manuals)..." autocomplete="off">
            <button type="submit" class="btn btn-primary btn-sm ai-w-send"><i class="fa fa-paper-plane"></i></button>
        </form>

        <div class="ai-w-output" style="min-height:90px;max-height:280px;overflow-y:auto;padding:8px 10px;border:1px solid rgba(128,128,128,0.22);border-radius:6px;background:rgba(128,128,128,0.04);line-height:1.45;">
            <span class="text-muted">Ready — click a quick action above or ask any question.
            @if(($manualsCount ?? 0) > 0)
                ({{ $manualsCount }} vendor manual{{ $manualsCount === 1 ? '' : 's' }} indexed)
            @endif
            </span>
        </div>
    @endif
</div>

@if(!empty($canUse) && !empty($isConfigured))
<script>
(function () {
    const root = document.getElementById(@json($wid));
    if (!root || root.dataset.aiBound === '1') return;
    root.dataset.aiBound = '1';

    const CHAT_URL = @json(route('ai_plugin.chat'));
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || @json(csrf_token());
    const form = root.querySelector('.ai-w-form');
    const input = root.querySelector('.ai-w-input');
    const sendBtn = root.querySelector('.ai-w-send');
    const outEl = root.querySelector('.ai-w-output');
    let busy = false;

    function esc(s) {
        return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function fmt(md) {
        return esc(md)
            .replace(/`([^`]+)`/g, '<code>$1</code>')
            .replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>')
            .replace(/\n/g, '<br>');
    }

    async function ask(text) {
        if (busy || !text.trim()) return;
        busy = true;
        sendBtn.disabled = true;
        outEl.innerHTML = '<span class="text-muted"><i class="fa fa-spinner fa-spin"></i> Investigating…</span>';
        try {
            const res = await fetch(CHAT_URL, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ message: text, context: { page_path: '/dashboard/widget' } })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) {
                outEl.innerHTML = '<span class="text-danger">' + esc(data.error || 'Request failed') + '</span>';
            } else {
                outEl.innerHTML = '<div>' + fmt(data.reply || '') + '</div>';
            }
        } catch (e) {
            outEl.innerHTML = '<span class="text-danger">' + esc(e.message) + '</span>';
        } finally {
            busy = false;
            sendBtn.disabled = false;
        }
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        const q = input.value.trim();
        if (!q) return;
        input.value = '';
        ask(q);
    });

    root.querySelectorAll('.ai-w-quick').forEach(function (btn) {
        btn.addEventListener('click', function () {
            ask(btn.getAttribute('data-prompt') || '');
        });
    });
})();
</script>
@endif
