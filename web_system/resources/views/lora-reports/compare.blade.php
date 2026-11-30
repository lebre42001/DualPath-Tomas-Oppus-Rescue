@extends('layouts.app')

@section('title', 'Compare LoRa Reports')
@section('page_label', 'LoRa review')
@section('page_heading', 'Compare possible related reports')
@section('page_subheading', 'Inspect the original submissions and the wording evidence. This comparison does not verify either report.')

@section('content')
    @php
        $comparisonLabels = ['confirmed' => 'Confirmed', 'needs_clarification' => 'Needs clarification', 'false_report' => 'False report', 'unverified' => 'Unverified'];
        $formatReceipt = static function (array $report): string {
            if (empty($report['receipt_at'])) return 'Not recorded';
            try {
                return \Illuminate\Support\Carbon::parse($report['receipt_at'])->timezone('Asia/Manila')->format('M d, Y h:i:s A');
            } catch (\Throwable) {
                return 'Not available';
            }
        };
    @endphp
    <section class="panel lora-compare-page">
        <div class="panel-head">
            <div class="panel-heading">
                <p class="panel-kicker">Explainable text comparison</p>
                <h2 class="panel-title">Separate reports, not merged incidents</h2>
                <p class="section-copy">The wording signals below are lightweight retrieval heuristics. They are not truth probabilities, severity scores, or proof of independent witnesses.</p>
            </div>
            <a class="btn btn-secondary" href="{{ $reviewUrl }}">Back to selected report</a>
        </div>

        <div class="lora-compare-grid">
            @foreach ([['report' => $comparison['selected'], 'label' => 'Selected report'], ['report' => $comparison['candidate'], 'label' => 'Possible match']] as $item)
                @php($report = $item['report'])
                <article class="detail-card lora-compare-report">
                    <p class="panel-kicker">{{ $item['label'] }}</p>
                    <h3>{{ $report['report_code'] ?: 'LoRa report' }} · {{ $report['origin_node'] }}</h3>
                    <dl class="lora-compare-metadata">
                        <div><dt>Message ID</dt><dd>{{ $report['message_id'] ?: 'Not available' }}</dd></div>
                        <div><dt>Reporter name</dt><dd>{{ $report['reporter_name'] ? $report['reporter_name'].' (self-declared)' : 'Not supplied' }}</dd></div>
                        <div><dt>Registered origin-node location</dt><dd>{{ $report['location_text'] ?: 'Not configured' }}@if ($report['registered_coordinates'])<br>{{ $report['registered_coordinates'] }}@endif</dd></div>
                        <div><dt>Actual incident landmark</dt><dd>{{ $report['landmark'] ?: 'Not supplied' }}</dd></div>
                        <div><dt>{{ $report['receipt_label'] }}</dt><dd>{{ $formatReceipt($report) }}</dd></div>
                        <div><dt>Existing report status</dt><dd>{{ ucfirst(str_replace('_', ' ', $report['status'])) }}</dd></div>
                        <div><dt>Existing LoRa verification</dt><dd>{{ $comparisonLabels[$report['verification']] ?? ucfirst(str_replace('_', ' ', $report['verification'])) }}</dd></div>
                    </dl>
                    <div>
                        <h4>Original description</h4>
                        <p class="lora-compare-original">{{ $report['description'] ?: 'No description provided.' }}</p>
                    </div>
                    @if ($report['missing_information'] !== [])
                        <div>
                            <h4>Missing information to check</h4>
                            <ul>@foreach ($report['missing_information'] as $missing)<li>{{ $missing }}</li>@endforeach</ul>
                        </div>
                    @endif
                </article>
            @endforeach
        </div>

        <section class="detail-card lora-compare-evidence">
            <h3>Why these reports were compared</h3>
            @if ($comparison['reasons'] === [])
                <p class="section-copy">No specific wording overlap was found. This page was opened directly; inspect the original reports on their own evidence.</p>
            @else
                <ul>@foreach ($comparison['reasons'] as $reason)<li>{{ $reason }}</li>@endforeach</ul>
            @endif
            @if ($comparison['cautions'] !== [])
                <h4>Information to check</h4>
                <ul>@foreach ($comparison['cautions'] as $caution)<li>{{ $caution }}</li>@endforeach</ul>
            @endif
            <p class="section-copy">Receipt time is when the server recorded the report, not when the incident necessarily happened. Registered coordinates identify the node, not the accident location. Compare the original descriptions before making an administrative decision.</p>
        </section>
    </section>
@endsection
