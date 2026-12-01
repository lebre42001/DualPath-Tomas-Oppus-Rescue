@extends('layouts.app')

@php
    $statusTone = static fn (string $status): string => match ($status) {
        'rejected' => 'red',
        'resolved' => 'green',
        'responding', 'dispatched', 'acknowledged' => 'blue',
        default => 'neutral',
    };
    $reviewUrl = static fn ($report): string => route($report->transmission_type === 'lora' ? 'lora-reports.index' : 'reports.index', [
        'review' => $report->id,
    ]).'#incident-report-'.$report->id;
    $statusLabel = static fn (string $status): string => match ($status) {
        'received' => 'Pending',
        'acknowledged' => 'Acknowledged',
        'dispatched' => 'Dispatched',
        'responding' => 'In progress',
        'resolved' => 'Resolved',
        'rejected' => 'Cancelled',
        default => ucfirst($status),
    };
@endphp

@section('title', 'Overview')
@section('page_label', 'Admin Response')
@section('page_heading', 'Overview')
@section('page_subheading', '')

@section('content')
    <section class="command-stat-grid admin-overview-stats" aria-label="Response summary">
        <article class="command-stat urgent">
            <span>Unassigned</span>
            <strong>{{ $stats['unassigned_reports'] }}</strong>
        </article>
        <article class="command-stat">
            <span>Active reports</span>
            <strong data-live-stat="active">{{ $stats['active_reports'] }}</strong>
        </article>
        <article class="command-stat danger">
            <span>Critical / Fatal</span>
            <strong data-live-stat="fatal">{{ $stats['fatal_alerts'] }}</strong>
        </article>
        <article class="command-stat">
            <span>Resolved today</span>
            <strong>{{ $stats['resolved_today'] }}</strong>
        </article>
    </section>

    <div class="admin-overview-toolbar">
        <nav class="button-row" aria-label="Response shortcuts">
            <a href="{{ route('monitoring') }}" class="btn btn-primary">Live Monitoring</a>
            <a href="{{ route('reports.index') }}" class="btn btn-secondary">Online Report</a>
            <a href="{{ route('lora-reports.index') }}" class="btn btn-secondary">LoRa Reports</a>
        </nav>
        <div class="admin-account-counts" aria-label="Registered accounts">
            <a href="{{ route('civilian-accounts.index') }}"><strong>{{ $stats['civilians'] }}</strong> Civilians</a>
            <span><strong>{{ $stats['responders'] }}</strong> Admins</span>
        </div>
    </div>

    <section class="command-dashboard-grid overview-dashboard">
        <article class="panel command-focus-panel">
            <div class="panel-head command-panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">Review reports</h2>
                </div>
                <div class="command-review-toolbar">
                    <div class="command-pager" data-command-pager-controls hidden>
                        <button type="button" class="command-page-btn" data-command-page-action="prev" aria-label="Show previous review reports" disabled>&larr;</button>
                        <span class="command-page-count" data-command-page-label>1 / 1</span>
                        <button type="button" class="command-page-btn" data-command-page-action="next" aria-label="Show next review reports">&rarr;</button>
                    </div>
                    <div class="command-review-controls" data-command-review-controls hidden>
                        <button type="button" class="command-review-nav" data-command-review-nav="up" aria-label="Show previous review reports" disabled>&uarr;</button>
                        <button type="button" class="command-review-nav" data-command-review-nav="down" aria-label="Show next review reports">&darr;</button>
                    </div>
                    <a href="{{ route('reports.index') }}" class="btn btn-secondary">Online Report</a>
                </div>
            </div>

            <div class="command-review-window" data-command-review-window data-page-size="2">
                <div class="command-review-list" data-command-review-list data-command-paged-list data-page-size="2">
                    @forelse ($moderationQueue as $report)
                        <article class="command-review-card" data-command-review-item data-command-page-item>
                            <div class="command-review-main">
                                <h3>{{ $report->incident_type }}</h3>
                                <span class="incident-code">{{ $report->report_code }}</span>
                                <p><strong>{{ $report->reporter_name ?: 'Unknown sender' }}</strong></p>
                                <p>{{ $report->location_text }}</p>
                            </div>
                            <div class="command-review-meta">
                                @include('reports.partials.ai-analysis', ['report' => $report, 'compact' => true])
                                @if ($report->reported_fatality_flag)
                                    <span class="tag red">POSSIBLE FATALITY · VERIFY NOW</span>
                                @endif
                                <span class="tag {{ $report->transmission_type === 'lora' ? 'amber' : 'blue' }}">{{ $report->transmission_type === 'lora' ? 'LoRa' : 'Online' }}</span>
                                <span class="tag {{ $statusTone($report->status) }}">{{ $statusLabel($report->status) }}</span>
                                @if ($report->transmission_type === 'lora')
                                    <span class="badge blue">Gateway {{ $report->lora_gateway_id ?: 'unknown' }}</span>
                                @endif
                            </div>
                            <p class="detail-copy">{{ \Illuminate\Support\Str::limit($report->description ?: 'No description provided.', 110) }}</p>
                            <div class="command-review-footer">
                                <span>{{ $report->assignedResponder?->name ?? 'Not assigned' }}</span>
                                <a href="{{ $reviewUrl($report) }}" class="btn btn-primary">Review</a>
                            </div>
                        </article>
                    @empty
                        <div class="command-empty-state">
                            <strong>No reports to review.</strong>
                        </div>
                    @endforelse
                </div>
            </div>
        </article>

        <aside class="command-side-stack">
            <article class="panel command-compact-panel">
                <div class="panel-heading">
                    <h2 class="panel-title">Report status</h2>
                </div>
                <div class="command-mini-metrics">
                    @foreach ($statusBreakdown as $label => $count)
                        <div><span>{{ match ($label) { 'Active Dispatch' => 'In progress', 'Rejected' => 'Cancelled', default => $label } }}</span><strong>{{ $count }}</strong></div>
                    @endforeach
                </div>
            </article>

            <article class="panel command-compact-panel">
                <div class="panel-heading">
                    <h2 class="panel-title">Severity</h2>
                    <small class="section-copy">All reports</small>
                </div>
                <div class="command-mini-metrics">
                    @foreach ($severityBreakdown as $label => $count)
                        <div><span>{{ $label === 'needs_review' ? 'Needs review' : $label }}</span><strong>{{ $count }}</strong></div>
                    @endforeach
                </div>
            </article>

            <article class="panel command-compact-panel">
                <div class="panel-heading">
                    <h2 class="panel-title">Report source</h2>
                </div>
                <div class="command-mini-metrics two">
                    <div><span>Online</span><strong>{{ $transmissionBreakdown['online'] }}</strong></div>
                    <div><span>LoRa</span><strong>{{ $transmissionBreakdown['lora'] }}</strong></div>
                </div>
            </article>
        </aside>
        <article class="panel command-compact-panel command-map-panel" id="command-map">
            <div class="panel-head command-panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">Node map</h2>
                </div>
                <div class="command-map-actions">
                    <a href="{{ route('admin.node-locations.index') }}" class="btn btn-secondary">Node locations</a>
                    <a href="{{ route('monitoring.lora-mesh') }}" class="btn btn-secondary">LoRa Mesh</a>
                </div>
            </div>
            <div class="map-shell command-map-shell">
                <div
                    class="map-canvas"
                    data-incident-map
                    data-map-scope="nodes"
                    data-node-map-caption="compact"
                    data-node-points="{{ $nodeMapPoints->toJson() }}"
                    data-node-points-url="{{ route('admin.node-locations.points') }}"
                    data-points="[]"
                ></div>
            </div>
            <div class="node-map-caption">
                <p data-node-map-status role="status">{{ $nodeMapPoints->count() }}/10 mapped</p>
                <p>Offline nodes stay visible.</p>
            </div>
        </article>

        <aside class="command-side-stack command-map-companion-stack">
            <article class="panel command-compact-panel">
                <div class="panel-heading">
                    <h2 class="panel-title">Node status</h2>
                </div>
                <p class="section-copy">Connections and battery.</p>
                <a href="{{ route('monitoring.lora-mesh') }}" class="btn btn-secondary">Open LoRa Mesh</a>
            </article>
        </aside>
        @include('admin.partials.report-audit')

    </section>

    <div class="command-audit-modal" data-command-audit-modal hidden>
        <div class="command-audit-modal-shell" role="dialog" aria-modal="true" aria-labelledby="command-audit-modal-title">
            <div class="command-audit-modal-head">
                <div class="command-audit-modal-title">
                    <p class="eyebrow">Incident Action Details</p>
                    <strong id="command-audit-modal-title" data-command-audit-modal-title>Incident action details</strong>
                </div>
                <button type="button" class="command-audit-modal-close" data-command-audit-modal-close aria-label="Close audit details">&times;</button>
            </div>
            <div class="command-audit-modal-body" data-command-audit-modal-body></div>
        </div>
    </div>
@endsection
