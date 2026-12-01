<article class="panel command-compact-panel command-audit-panel" id="report-audit-history">
    <div class="panel-head command-panel-head">
        <div class="panel-heading">
            <h2 class="panel-title">Admin activity</h2>
        </div>
        <span class="tag neutral">{{ $auditTrail->total() }} {{ $auditTrail->total() === 1 ? 'action' : 'actions' }}</span>
    </div>
    <div class="command-table-wrap">
        <table class="command-audit-table">
            <thead><tr><th>Action</th><th>Incident</th><th>Source</th><th>Status</th><th>Actor</th><th>Time</th></tr></thead>
            <tbody>@include('admin.partials.report-audit-rows')</tbody>
        </table>
    </div>
    <div class="audit-history-footer">
        <span>{{ $auditTrail->count() }} of {{ $auditTrail->total() }} {{ $auditTrail->total() === 1 ? 'action' : 'actions' }}</span>
        <button type="button" class="btn btn-secondary" data-audit-history-open aria-haspopup="dialog" aria-controls="audit-history-dialog">View all</button>
    </div>
</article>
@include('admin.partials.report-audit-list-modal')
