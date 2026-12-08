<script>
/**
 * Shared LibreNMS AI Front-End Utilities (v2.19.0 — Section 10).
 * Consolidates CSRF resolution, Investigation Mode state (Quick Ask / Investigate / Deep Analysis),
 * Raw Evidence JSON export, Source Freshness & Execution Time badges, Regenerate-without-collection,
 * and AbortController stream cancellation across all AI UI surfaces.
 */
(function () {
    if (window.LnmsAiShared) return;

    const MODE_KEY = 'lnms_ai_investigation_mode_v1';
    const REGEN_URL = @json(route('ai_plugin.chat.regenerate'));
    const CSRF_FALLBACK = @json(csrf_token());

    window.LnmsAiShared = {
        getCsrf: function () {
            return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || CSRF_FALLBACK || '';
        },

        getInvestigationMode: function () {
            try {
                const m = localStorage.getItem(MODE_KEY);
                return (m === 'quick' || m === 'investigate' || m === 'deep') ? m : 'investigate';
            } catch (e) {
                return 'investigate';
            }
        },

        setInvestigationMode: function (mode) {
            const clean = (mode === 'quick' || mode === 'investigate' || mode === 'deep') ? mode : 'investigate';
            try { localStorage.setItem(MODE_KEY, clean); } catch (e) {}
            return clean;
        },

        exportRawEvidence: function (payload, filenamePrefix) {
            const json = JSON.stringify({
                exported_at: new Date().toISOString(),
                question: payload.question || '',
                reply: payload.reply || '',
                tools_used: payload.tools_used || [],
                evidence_links: payload.evidence_links || [],
                execution_meta: payload.execution_meta || null,
            }, null, 2);
            const blob = new Blob([json], { type: 'application/json;charset=utf-8' });
            const a = document.createElement('a');
            a.href = URL.createObjectURL(blob);
            a.download = (filenamePrefix || 'librenms-ai-evidence') + '-' + Date.now() + '.json';
            document.body.appendChild(a);
            a.click();
            setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
        },

        formatExecutionMeta: function (toolsUsed, executionMeta) {
            const count = Array.isArray(toolsUsed) ? toolsUsed.length : ((executionMeta && executionMeta.tool_count) || 0);
            let totalMs = (executionMeta && typeof executionMeta.total_tool_ms === 'number') ? executionMeta.total_tool_ms : 0;
            if (totalMs === 0 && Array.isArray(toolsUsed)) {
                toolsUsed.forEach(function (t) { totalMs += (t && t.duration_ms) ? Number(t.duration_ms) : 0; });
            }
            const fetched = (executionMeta && executionMeta.fetched_at) ? new Date(executionMeta.fetched_at) : new Date();
            const hh = String(fetched.getUTCHours()).padStart(2, '0');
            const mm = String(fetched.getUTCMinutes()).padStart(2, '0');
            const dur = totalMs >= 1000 ? (totalMs / 1000).toFixed(1) + 's' : totalMs + 'ms';
            return count + ' tool' + (count === 1 ? '' : 's') + ' · ' + dur + ' · Fresh ' + hh + ':' + mm + ' UTC';
        },

        regenerateExplanation: async function (question, previousReply, style, modelProfile) {
            const resp = await fetch(REGEN_URL, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': window.LnmsAiShared.getCsrf(),
                },
                body: JSON.stringify({
                    question: question || 'Explain this investigation',
                    previous_reply: previousReply || '',
                    style: style || 'concise',
                    model_profile: modelProfile || null,
                }),
            });
            return await resp.json();
        },

        buildComparePrompt: function (a, b) {
            return 'Compare ' + a + ' and ' + b + ' side by side (hardware/OS, port/link health, VLANs, errors/deltas, optics, Oxidized config differences, and active alerts). Highlight any inconsistencies.';
        },
    };
})();
</script>
