@extends('layouts.librenmsv1')

@section('title', 'Proactive Network Health — LibreNMS AI')

@section('content')
<div class="container-fluid" style="padding:14px 18px;">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:16px;">
        <div>
            <h3 style="margin:0;font-weight:700;"><i class="fa fa-heartbeat text-primary"></i> Proactive Network Health Dashboard</h3>
            <small class="text-muted">Unified live LAN health KPIs, correlated INC-AI incidents, recommended investigations, scheduled scans &amp; Auto Feed · Updated: {{ $snapshot['generated_at'] ?? '' }}</small>
        </div>
        <div style="display:flex;gap:8px;align-items:center;">
            <a href="{{ route('ai_plugin.health_dashboard', ['refresh' => 1]) }}" class="btn btn-default btn-sm"><i class="fa fa-refresh"></i> Refresh Now</a>
            <a href="{{ route('ai_plugin.index') }}" class="btn btn-primary btn-sm"><i class="fa fa-magic"></i> Open LibreNMS AI Chat</a>
        </div>
    </div>

    @php
        $kpis = $snapshot['kpis'] ?? [];
        $recs = $snapshot['recommended_investigations'] ?? [];
        $feed = $snapshot['auto_feed'] ?? [];
        $sched = $snapshot['scheduled_jobs'] ?? [];
    @endphp

    {{-- 6 Proactive LAN Health KPI Cards --}}
    <div class="row" style="margin-bottom:14px;">
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/optics-health']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #f59e0b;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Degrading optical links</div>
                        <div style="font-size:34px;font-weight:800;color:#d97706;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['degrading_optical_links'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/drift-audit']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #f59e0b;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Configuration drift</div>
                        <div style="font-size:34px;font-weight:800;color:#d97706;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['configuration_drift'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/broadcast-storm']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #ef4444;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Suspected network loops</div>
                        <div style="font-size:34px;font-weight:800;color:#dc2626;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['suspected_network_loops'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/endpoint-diagnose']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #f59e0b;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Unstable NAC ports</div>
                        <div style="font-size:34px;font-weight:800;color:#d97706;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['unstable_nac_ports'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/security-audit']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #6b7280;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Aging hardware</div>
                        <div style="font-size:34px;font-weight:800;color:#4b5563;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['aging_hardware'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
        <div class="col-sm-6 col-md-4" style="margin-bottom:12px;">
            <a href="{{ route('ai_plugin.index', ['prompt' => '/incidents']) }}" style="text-decoration:none;color:inherit;">
                <div class="panel panel-default" style="margin:0;border-left:4px solid #ef4444;border-radius:8px;">
                    <div class="panel-body">
                        <div class="text-muted" style="font-size:12px;font-weight:600;">Correlated incidents</div>
                        <div style="font-size:34px;font-weight:800;color:#dc2626;line-height:1.2;margin-top:4px;">{{ (int) ($kpis['correlated_incidents'] ?? 0) }}</div>
                    </div>
                </div>
            </a>
        </div>
    </div>

    {{-- Recommended Investigations --}}
    <div class="panel panel-default" style="border-radius:8px;">
        <div class="panel-heading"><strong><i class="fa fa-compass"></i> Recommended Investigations</strong></div>
        <div class="list-group">
            @forelse($recs as $r)
                @php
                    $sev = (string) ($r['severity'] ?? 'Medium');
                    $badgeCls = $sev === 'Critical' ? 'label-danger' : ($sev === 'High' ? 'label-warning' : 'label-info');
                @endphp
                <a href="{{ route('ai_plugin.index', ['prompt' => (string) ($r['prompt'] ?? '')]) }}" class="list-group-item" style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
                    <div>
                        <span class="label {{ $badgeCls }}" style="margin-right:8px;">{{ $sev }}</span>
                        <strong>{{ $r['title'] ?? '' }}</strong>
                    </div>
                    <span class="btn btn-xs btn-default"><i class="fa fa-play"></i> Investigate</span>
                </a>
            @empty
                <div class="list-group-item text-muted">No proactive anomalies detected right now — all 6 LAN health indicators are clear.</div>
            @endforelse
        </div>
    </div>

    {{-- Unified Auto Feed & Scheduled Automations --}}
    <div class="row">
        <div class="col-md-7">
            <div class="panel panel-default" style="border-radius:8px;">
                <div class="panel-heading"><strong><i class="fa fa-bolt"></i> Autonomous Investigations &amp; PIR Feed</strong></div>
                <div class="list-group">
                    @forelse($feed as $item)
                        <div class="list-group-item">
                            <div style="display:flex;justify-content:space-between;gap:8px;">
                                <strong>{{ $item['title'] ?? 'Autonomous Report' }}</strong>
                                <small class="text-muted">{{ $item['created_at'] ?? '' }}</small>
                            </div>
                            <div class="text-muted" style="font-size:12px;margin-top:4px;">{{ \Illuminate\Support\Str::limit(strip_tags((string) ($item['markdown'] ?? '')), 180) }}</div>
                        </div>
                    @empty
                        <div class="list-group-item text-muted">No autonomous watch or digest items recorded yet.</div>
                    @endforelse
                </div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="panel panel-default" style="border-radius:8px;">
                <div class="panel-heading"><strong><i class="fa fa-clock-o"></i> Scheduled Scans &amp; Automations</strong></div>
                <div class="list-group">
                    @forelse($sched as $sj)
                        <div class="list-group-item" style="display:flex;justify-content:space-between;align-items:center;">
                            <div>
                                <strong>{{ $sj['name'] ?? 'Scheduled Job' }}</strong>
                                <div class="text-muted" style="font-size:11px;"><code>{{ $sj['cron'] ?? '' }}</code> · Last: {{ $sj['last_run_at'] ?? 'never' }}</div>
                            </div>
                            <span class="label {{ !empty($sj['enabled']) ? 'label-success' : 'label-default' }}">{{ !empty($sj['enabled']) ? 'Active' : 'Paused' }}</span>
                        </div>
                    @empty
                        <div class="list-group-item text-muted">No custom scheduled AI scans configured yet. Add them in AI Settings → Proactive Digest.</div>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
