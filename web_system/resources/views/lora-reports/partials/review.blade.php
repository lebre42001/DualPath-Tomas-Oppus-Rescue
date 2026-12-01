@php
    $labels = ['received' => 'Pending review', 'acknowledged' => 'Under review', 'dispatched' => 'Dispatched', 'responding' => 'Responding', 'resolved' => 'Done', 'rejected' => 'Cancelled'];
    $ingest = collect($report->coordination_log ?? [])->firstWhere('event', 'lora_alert_ingested') ?? [];
    $formatTime = static fn ($value) => $value?->timezone('Asia/Manila')->format('M d, Y h:i:s A') ?? 'Not available';
    $verificationLabels = ['unverified' => 'Unverified', 'confirmed' => 'Confirmed', 'needs_clarification' => 'Needs clarification', 'false_report' => 'False report'];
    $loraDeleteReturnTo = request()->routeIs('monitoring*') ? 'monitoring' : 'lora-reports';
@endphp
<div class="incident-feed-expanded dashboard-modal-source lora-review-detail report-review-simple">
    <div class="lora-review-heading">
        <div class="lora-review-heading-copy">
            <p class="panel-kicker">{{ $report->lora_sender_id ?: 'LoRa node' }} · {{ $report->report_code }}</p>
            <h2>{{ $report->incident_type }}</h2>
            <div class="tag-row"><span class="tag blue">{{ $labels[$report->status] ?? ucfirst($report->status) }}</span><span class="tag neutral">{{ $report->severity_display }}</span></div>
            <p><strong>Verification:</strong> {{ $verificationLabels[$report->lora_verification ?? 'unverified'] ?? 'Unverified' }}</p>
            <p class="section-copy">Received {{ $formatTime($report->created_at) }} | PHT</p>
        </div>
        <a class="btn btn-secondary" href="{{ route('lora-reports.print', $report) }}" target="_blank" rel="noopener">Print report</a>
    </div>
    <section class="detail-card">
        <h3>Description</h3>
        <p class="lora-review-description">{{ $report->description ?: 'No description provided.' }}</p>
    </section>
    @if (auth()->user()?->is_admin)
    <details class="detail-card lora-related-panel review-secondary-details" data-lora-related-reports data-endpoint="{{ route('lora-reports.related', $report) }}">
        <summary>Related reports</summary>
        <div class="lora-related-heading">
            <div>
                <h3>Possibly related reports</h3>
                <p class="section-copy">Matching wording can help find reports about the same incident. It does not confirm the event or show that reporters are independent witnesses. Reporter names are self-declared and are not used for matching.</p>
            </div>
            <button type="button" class="btn btn-secondary" data-lora-related-load>Check possible matches</button>
        </div>
        <p class="lora-related-window section-copy" data-lora-related-window></p>
        <div data-lora-related-results aria-live="polite">
            <p class="section-copy">Suggestions are generated on request. This does not change report status or queue a LoRa reply.</p>
        </div>
    </details>
    @endif
    <section class="detail-card">
        <h3>Location</h3>
        <p><strong>Node location:</strong> {{ $report->location_text ?: 'Not configured' }}</p>
        <p><strong>Accident landmark:</strong> {{ $report->lora_incident_landmark ?: 'Not supplied' }}</p>
        @if ($report->latitude !== null && $report->longitude !== null)
            <a class="btn btn-secondary" href="https://www.google.com/maps/search/?api=1&amp;query={{ rawurlencode($report->latitude.','.$report->longitude) }}" target="_blank" rel="noopener">View map</a>
        @endif
    </section>
    <section class="detail-card" data-lora-description-analysis>
        <h3>Severity</h3>
        @include('reports.partials.ai-analysis', ['report' => $report, 'compact' => true])
        @include('reports.partials.severity-review-form', ['report' => $report, 'simplifiedReview' => true])
    </section>

    <section class="detail-card">
        <h3>Verify report</h3>
        <p class="section-copy">Reporter names are self-declared, not verified identities. Older node firmware may show the node name instead.</p>
        <p class="section-copy">This records whether the report is credible. Rescue progress is managed separately below. Repeat submissions alone do not prove a false report.</p>
        @if ($report->lora_verified_at)
            <p>{{ $verificationLabels[$report->lora_verification] ?? 'Unverified' }} · {{ $formatTime($report->lora_verified_at) }}</p>
            <p>{{ $report->lora_verification_notes }}</p>
        @endif
        <form method="POST" action="{{ route('lora-reports.verification', $report) }}" class="stack">
            @csrf
            <input type="hidden" name="review_report_id" value="{{ $report->id }}">
            <label>Result<select name="verification" required>
                <option value="">Select after checking the report</option>
                @foreach (array_diff_key($verificationLabels, ['unverified' => true]) as $value => $label)
                    <option value="{{ $value }}" @selected($report->lora_verification === $value)>{{ $label }}</option>
                @endforeach
            </select></label>
            <label>Review note<textarea class="textarea" name="verification_notes" rows="2" maxlength="500" required placeholder="Record what you checked or ask for the missing details.">{{ $report->lora_verification_notes }}</textarea></label>
            <button type="submit" class="btn btn-primary">Save verification</button>
        </form>
    </section>
    <section class="detail-card">
        <h3>Response</h3>
        @if ($report->response_notes)<p class="lora-review-description">{{ $report->response_notes }}</p>@endif
        <p class="section-copy">Reply via LoRa. A gateway broadcast does not confirm node receipt.</p>
        <form method="POST" action="{{ route('reports.coordination', $report) }}" class="stack">
            @csrf
            <input type="hidden" name="review_report_id" value="{{ $report->id }}">
            @if ((int) old('review_report_id') === $report->id && $errors->any())
                <p class="flash error" role="alert">{{ $errors->first() }}</p>
            @endif
            <label>Message to sender<textarea name="response_notes" class="textarea" maxlength="1000" rows="3" placeholder="Optional for acknowledgment; required for Respond or Cancel">{{ (int) old('review_report_id') === $report->id ? old('response_notes', $report->response_notes) : $report->response_notes }}</textarea></label>
            <p class="section-copy">LoRa replies are shortened. Keep the message brief.</p>
            <div class="action-row">
                @if ($report->status === 'received')<button type="submit" name="status" value="acknowledged" class="btn btn-primary">Acknowledge</button>@endif
                <button type="submit" name="status" value="responding" class="btn btn-secondary">Respond</button>
                <button type="submit" name="status" value="resolved" class="btn btn-secondary">Set Done</button>
                <button type="submit" name="status" value="rejected" class="btn btn-danger">Cancel report</button>
                <button type="button" class="btn btn-secondary" data-report-row-close>Close</button>
            </div>
        </form>
        @if (auth()->user()?->is_admin)
            <form method="POST" action="{{ route('reports.destroy', $report) }}" data-lora-report-delete onsubmit="return confirm('Delete this LoRa report permanently? This cannot be undone. Admin audit history will remain.');">
                @csrf
                @method('DELETE')
                <input type="hidden" name="return_to" value="{{ $loraDeleteReturnTo }}">
                <button type="submit" class="btn btn-danger" aria-label="Delete LoRa report {{ $report->report_code }}">Delete report</button>
            </form>
        @endif
    </section>
    <details class="detail-card review-secondary-details">
        <summary>Report details</summary>
        <p class="section-copy">Website times use Philippines time (Asia/Manila). The original node timestamp is shown as supplied.</p>
        <dl class="lora-review-metadata">
            <div><dt>Reporter name</dt><dd>{{ $report->reporter_name ?: 'Unknown sender' }}</dd></div>
            <div><dt>Message ID</dt><dd>{{ $report->lora_sequence ?: 'Not available' }}</dd></div>
            <div><dt>Origin node</dt><dd>{{ $report->lora_sender_id ?: 'Unknown' }}</dd></div>
            <div><dt>Gateway</dt><dd>{{ $report->lora_gateway_id ?: 'Unknown' }}</dd></div>
            <div><dt>Received on website</dt><dd>{{ $formatTime($report->created_at) }}</dd></div>
            <div><dt>Original submitted time</dt><dd>{{ $ingest['created_at'] ?? 'Not supplied by node' }}</dd></div>
            <div><dt>Location</dt><dd>{{ $report->location_text ?: 'Location not configured' }}</dd></div>
            <div><dt>Actual accident landmark</dt><dd>{{ $report->lora_incident_landmark ?: 'Not supplied by older firmware' }}</dd></div>
            <div><dt>Radio authentication</dt><dd>{{ $report->lora_radio_auth === 'hmac-sha256-v2' ? 'Origin tag verified by gateway (v2)' : 'Legacy — origin tag not verified' }}</dd></div>
            <div><dt>Coordinates</dt><dd>@if ($report->latitude !== null && $report->longitude !== null){{ $report->latitude }}, {{ $report->longitude }} <a href="https://www.google.com/maps/search/?api=1&amp;query={{ rawurlencode($report->latitude.','.$report->longitude) }}" target="_blank" rel="noopener">Open map</a>@else Not registered @endif</dd></div>
            <div><dt>Route / hops</dt><dd>{{ $ingest['route'] ?? 'Not supplied' }} / {{ $ingest['hop'] ?? 'Unknown' }}</dd></div>
            <div><dt>Battery at submission</dt><dd>{{ ($ingest['battery'] ?? null) && ! in_array(strtoupper($ingest['battery']), ['NA', 'N/A']) ? $ingest['battery'] : 'No voltage reading' }}</dd></div>
            <div><dt>Gateway radio signal</dt><dd>RSSI {{ $report->lora_gateway_rssi ?? '—' }} dBm · SNR {{ $report->lora_gateway_snr ?? '—' }} dB</dd></div>
            <div><dt>Status updated</dt><dd>{{ $formatTime($report->status_updated_at) }}</dd></div>
            <div><dt>Acknowledgment queued</dt><dd>{{ $report->lora_ack_queued_at ? $formatTime($report->lora_ack_queued_at) : 'Awaiting admin action' }}</dd></div>
            <div><dt>Gateway broadcast</dt><dd>{{ $report->lora_ack_delivered_at ? $formatTime($report->lora_ack_delivered_at) : 'Not broadcast yet' }}</dd></div>
        </dl>
    </details>
    @if (count($report->coordination_log ?? []))
        <details class="detail-card"><summary>Report history</summary>
            @foreach ($report->coordination_log as $entry)
                <p>{{ $entry['label'] ?? (($entry['event'] ?? '') === 'lora_alert_ingested' ? 'Received from '.$report->lora_sender_id : 'Report update') }} · {{ $entry['occurred_at'] ?? $entry['at'] ?? '' }}@if (! empty($entry['response_notes']))<br>{{ $entry['response_notes'] }}@endif</p>
            @endforeach
        </details>
    @endif
</div>
