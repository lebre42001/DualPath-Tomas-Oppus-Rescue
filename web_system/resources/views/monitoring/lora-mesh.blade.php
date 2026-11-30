@extends('layouts.app')

@section('title', 'LoRa Nodes')
@section('page_label', 'Monitoring')
@section('page_heading', 'LoRa Nodes')
@section('page_subheading', 'Live status')

@section('content')
    <section class="panel lora-mesh-panel">
        <div class="panel-head lora-mesh-toolbar">
            <div class="panel-heading">
                <h2 class="panel-title">Node status</h2>
                <div class="lora-mesh-refresh-status">
                    <span data-lora-refresh-state role="status" aria-live="polite">Connecting</span>
                    <span>Updated <time data-lora-last-checked>—</time></span>
                </div>
            </div>
            <div class="lora-mesh-actions">
                @if (auth()->user()?->is_admin)
                    <a href="{{ route('admin.node-locations.index') }}" class="btn btn-secondary">Locations</a>
                @endif
                <a href="{{ route('lora-reports.index') }}" class="btn btn-primary">LoRa reports</a>
                <a href="{{ route('monitoring') }}" class="btn btn-secondary">Live Monitoring</a>
                <button type="button" class="btn btn-secondary" data-lora-refresh>Refresh</button>
            </div>
        </div>
        <div class="lora-mesh-tools">
            <label class="lora-node-search">
                <span class="sr-only">Search nodes, status, route or location</span>
                <input type="search" data-lora-search placeholder="Search nodes" autocomplete="off">
            </label>
            <details class="lora-mesh-guide">
                <summary>Quick guide</summary>
                <div>
                    <p><strong>Reachable:</strong> heartbeat or SOS within 30 sec. <strong>Unreachable:</strong> no heartbeat for over 30 sec, up to 2 min.</p>
                    <p><strong>Waiting:</strong> detected by a peer; awaiting heartbeat. <strong>Unavailable:</strong> no heartbeat yet or over 2 min old, without recent discovery. This does not confirm power-off.</p>
                    <p><strong>Delay (RTT):</strong> round trip through LoRa and the website. Lower is faster; expires after 120 sec. Not upload speed.</p>
                    <p><strong>Signal (RSSI):</strong> last hop at the gateway. Less negative is stronger: -47 dBm is stronger than -110 dBm. Bands are estimates; check SNR and route in node details.</p>
                    <p><strong>Last reading:</strong> historical data. <strong>Expired:</strong> RTT over 120 sec old. <strong>—:</strong> no reading.</p>
                    <p><strong>Battery:</strong> measured voltage, not percentage. Missing data may need sensor wiring or firmware support.</p>
                    <p><strong>Updates:</strong> every 5 sec; paused in hidden tabs.</p>
                    @if (auth()->user()?->is_admin)<p><strong>Restart:</strong> open a node's details. Requires updated firmware and a recent connection. Queued does not mean restarted; wait for signed confirmation.</p>@endif
                </div>
            </details>
        </div>

        <div data-lora-node-list aria-busy="true">
            @include('monitoring.partials.lora-node-list', [
                'loraNodes' => $loraNodes,
                'activeNodeCount' => $activeNodeCount,
                'latestNodeUpdate' => $latestNodeUpdate,
            ])
        </div>
    </section>
    @if (auth()->user()?->is_admin)
        <div class="lora-restart-modal" data-node-restart-modal hidden>
            <section class="lora-restart-dialog" role="dialog" aria-modal="true" aria-labelledby="lora-restart-title" aria-describedby="lora-restart-message" tabindex="-1">
                <h2 id="lora-restart-title" data-node-restart-title>Restart node?</h2>
                <p id="lora-restart-message" data-node-restart-message></p>
                <p class="lora-restart-feedback" data-node-restart-feedback role="status" aria-live="polite"></p>
                <div class="button-row">
                    <button type="button" class="btn btn-secondary" data-node-restart-cancel>Cancel</button>
                    <button type="button" class="btn btn-primary" data-node-restart-confirm>Restart node</button>
                </div>
            </section>
        </div>
    @endif

    <script>
        (() => {
            const list = document.querySelector('[data-lora-node-list]');
            const search = document.querySelector('[data-lora-search]');
            const lastChecked = document.querySelector('[data-lora-last-checked]');
            const refreshState = document.querySelector('[data-lora-refresh-state]');
            const refreshButton = document.querySelector('[data-lora-refresh]');
            const endpoint = @json(route('monitoring.lora-mesh.nodes'));
            let refreshing = false;

            const applySearch = () => {
                const term = (search?.value || '').trim().toLowerCase();
                let visible = 0;
                list?.querySelectorAll('[data-lora-node-card]').forEach((card) => {
                    const matches = !term || (card.dataset.search || '').includes(term);
                    card.hidden = !matches;
                    if (matches) visible++;
                });
                const empty = list?.querySelector('[data-lora-filter-empty]');
                if (empty) empty.hidden = !term || visible > 0;
            };

            const refreshNodes = async () => {
                if (refreshing || document.hidden || !list || document.querySelector('[data-node-restart-modal]')?.hidden === false) return;
                refreshing = true;
                refreshButton.disabled = true;
                list.setAttribute('aria-busy', 'true');
                try {
                    const response = await fetch(endpoint, {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                        cache: 'no-store',
                    });
                    if (!response.ok || response.redirected) throw new Error('Monitor request failed');
                    const markup = await response.text();
                    if (document.querySelector('[data-node-restart-modal]')?.hidden === false) return;
                    const expanded = new Set(Array.from(list.querySelectorAll('[data-lora-node-card][open]'), node => node.dataset.nodeId));
                    const focusedNode = document.activeElement?.closest('[data-lora-node-card]')?.dataset.nodeId;
                    const focusRestart = document.activeElement?.matches('[data-node-restart]');
                    list.innerHTML = markup;
                    list.querySelectorAll('[data-lora-node-card]').forEach((node) => {
                        node.open = expanded.has(node.dataset.nodeId);
                        if (node.dataset.nodeId === focusedNode) (focusRestart ? node.querySelector('[data-node-restart]:not(:disabled)') || node.querySelector('summary') : node.querySelector('summary'))?.focus({ preventScroll: true });
                    });
                    lastChecked.textContent = new Date().toLocaleTimeString();
                    refreshState.textContent = 'Live';
                    refreshState.title = 'Updates every 5 seconds';
                    refreshState.dataset.state = 'live';
                    applySearch();
                } catch (error) {
                    refreshState.textContent = 'Update failed';
                    refreshState.title = 'Showing previous data';
                    refreshState.dataset.state = 'error';
                } finally {
                    list.setAttribute('aria-busy', 'false');
                    refreshing = false;
                    refreshButton.disabled = false;
                }
            };

            search?.addEventListener('input', applySearch);
            refreshButton?.addEventListener('click', refreshNodes);
            document.addEventListener('stitch:node-restart-updated', refreshNodes);
            document.addEventListener('visibilitychange', () => {
                if (!document.hidden) refreshNodes();
            });
            window.setInterval(refreshNodes, 5000);
            refreshNodes();
        })();
    </script>
@endsection
