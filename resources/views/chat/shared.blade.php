@extends('layouts.librenmsv1')

@section('title', ($snapshot['title'] ?? 'Shared Investigation').' — LibreNMS AI')

@section('content')
<div class="container-fluid" style="max-width: 1100px; padding-bottom: 40px;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin:10px 0 14px 0;">
        <div>
            <h3 style="margin:0;"><i class="fa fa-share-alt text-primary"></i> {{ $snapshot['title'] ?? 'Shared AI Investigation' }}</h3>
            <small class="text-muted">
                Shared by <strong>{{ $snapshot['created_by'] ?? 'noc' }}</strong>
                &middot; {{ $snapshot['created_at'] ?? '' }}
                &middot; ID <code>{{ $snapshot['id'] ?? '' }}</code>
                @if(! empty($snapshot['matched_skills']))
                    &middot; Skills:
                    @foreach($snapshot['matched_skills'] as $sk)
                        <span class="label label-info">{{ $sk }}</span>
                    @endforeach
                @endif
            </small>
        </div>
        <div style="display:flex;gap:6px;">
            <a href="{{ route('ai_plugin.index') }}" class="btn btn-default btn-sm"><i class="fa fa-comments"></i> Open AI Chat</a>
            <button type="button" class="btn btn-default btn-sm" onclick="window.print()"><i class="fa fa-print"></i> Print / PDF</button>
            @if(! empty($canRevoke))
                <button type="button" id="btn-revoke-share" class="btn btn-danger btn-sm"><i class="fa fa-trash"></i> Revoke Snapshot</button>
            @endif
        </div>
    </div>

    @if(! empty($snapshot['question']))
        <div class="panel panel-info">
            <div class="panel-heading"><strong><i class="fa fa-question-circle"></i> Investigation Prompt</strong></div>
            <div class="panel-body" style="white-space:pre-wrap;">{{ $snapshot['question'] }}</div>
        </div>
    @endif

    @if(! empty($snapshot['images']))
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-area-chart"></i> Captured LibreNMS Graphs</strong></div>
            <div class="panel-body" style="display:flex;flex-wrap:wrap;gap:10px;">
                @foreach($snapshot['images'] as $img)
                    @php
                        $imgSrc = ! empty($img['data'])
                            ? 'data:'.($img['mimeType'] ?? 'image/png').';base64,'.$img['data']
                            : (string) ($img['url'] ?? '');
                    @endphp
                    @if($imgSrc !== '')
                        <a href="{{ $imgSrc }}" target="_blank" rel="noopener">
                            <img src="{{ $imgSrc }}" alt="{{ $img['tool'] ?? 'graph' }}" style="max-width:500px;max-height:200px;border:1px solid rgba(128,128,128,0.25);border-radius:4px;">
                        </a>
                    @endif
                @endforeach
            </div>
        </div>
    @endif

    <div class="panel panel-default">
        <div class="panel-heading"><strong><i class="fa fa-magic"></i> AI Analysis &amp; Findings (Read-Only Snapshot)</strong></div>
        <div class="panel-body" id="shared-reply-body" style="line-height:1.55;font-size:13.5px;"></div>
    </div>

    @if(! empty($snapshot['tools_used']))
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-wrench"></i> Tools Executed ({{ count($snapshot['tools_used']) }})</strong></div>
            <div class="panel-body" style="display:flex;flex-wrap:wrap;gap:6px;">
                @foreach($snapshot['tools_used'] as $t)
                    <span class="label {{ ! empty($t['is_error']) ? 'label-danger' : 'label-default' }}">
                        {{ $t['name'] ?? 'tool' }} ({{ (int) ($t['duration_ms'] ?? 0) }}ms)
                    </span>
                @endforeach
            </div>
        </div>
    @endif
</div>

<script>
(function () {
    const rawReply = @json((string) ($snapshot['reply'] ?? ''));
    const bodyEl = document.getElementById('shared-reply-body');
    const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    let html = esc(rawReply);
    html = html.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, function (_m, _lang, code) {
        return '<pre style="padding:10px;border-radius:5px;overflow-x:auto;"><code>' + code + '</code></pre>';
    });
    html = html.replace(/`([^`\n]+)`/g, '<code>$1</code>');
    html = html.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/^###\s+(.+)$/gm, '<h4 style="margin:12px 0 6px 0;font-weight:700;">$1</h4>');
    html = html.replace(/^##\s+(.+)$/gm, '<h3 style="margin:14px 0 6px 0;font-weight:700;">$1</h3>');
    html = html.replace(/\n/g, '<br>');
    if (bodyEl) bodyEl.innerHTML = html;

    const revokeBtn = document.getElementById('btn-revoke-share');
    if (revokeBtn) {
        revokeBtn.addEventListener('click', async function () {
            if (!confirm('Permanently revoke and delete this shared snapshot?')) return;
            const res = await fetch(@json(route('ai_plugin.share.delete', ['shareId' => $snapshot['id'] ?? ''])), {
                method: 'DELETE',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': (document.querySelector('meta[name="csrf-token"]') || {}).content || ''
                }
            });
            if (res.ok) {
                window.location.href = @json(route('ai_plugin.index'));
            }
        });
    }
})();
</script>
@endsection
