@php
    $telemetryGuide = \App\Support\LoraTelemetryGuide::class;
@endphp
<section class="lora-telemetry-legend" aria-label="RTT and radio signal legend" data-lora-telemetry-legend>
    <div class="lora-telemetry-legend-grid">
        <article>
            <h3>Delay (RTT)</h3>
            <ul>
                <li><span class="tag green">Fast</span> &le; {{ number_format($telemetryGuide::RTT_FAST_MAX) }} ms</li>
                <li><span class="tag amber">Moderate</span> {{ number_format($telemetryGuide::RTT_FAST_MAX + 1) }}&ndash;{{ number_format($telemetryGuide::RTT_MODERATE_MAX) }} ms</li>
                <li><span class="tag red">Slow</span> &gt; {{ number_format($telemetryGuide::RTT_MODERATE_MAX) }} ms</li>
            </ul>
        </article>
        <article>
            <h3>Signal (RSSI)</h3>
            <ul>
                <li><span class="tag green">Strong</span> &ge; {{ $telemetryGuide::RSSI_STRONG_MIN }} dBm</li>
                <li><span class="tag amber">Fair</span> {{ $telemetryGuide::RSSI_FAIR_MIN }} to &lt; {{ $telemetryGuide::RSSI_STRONG_MIN }} dBm</li>
                <li><span class="tag red">Weak</span> &lt; {{ $telemetryGuide::RSSI_FAIR_MIN }} dBm</li>
            </ul>
        </article>
    </div>
</section>
