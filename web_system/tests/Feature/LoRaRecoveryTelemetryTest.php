<?php

namespace Tests\Feature;

use App\Models\LoraNodeRestartCommand;
use App\Models\LoraNodeState;
use App\Models\User;
use App\Services\LoraNodeRestartService;
use App\Support\LoraMeshNodeDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LoRaRecoveryTelemetryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->startOfSecond());
        config(['services.lora_ingest.token' => 'recovery-fixture-token']);
    }

    public function test_recovery_telemetry_requires_gateway_auth_and_stores_capture_age_and_uint32_counters(): void
    {
        $this->postJson('/api/v1/lora/heartbeat', $this->payload())->assertUnauthorized();
        $this->assertDatabaseCount('lora_node_states', 0);
        $this->heartbeat(['received_age_ms' => 12000, 'recovery_count' => 4294967295,
            'radio_recovery_count' => 4294967295])->assertOk();
        $state = LoraNodeState::query()->sole();
        $this->assertSame('watchdog-v1', $state->recovery_protocol);
        $this->assertSame('ready', $state->recovery_state);
        $this->assertSame('power_on', $state->reset_reason);
        $this->assertSame(4294967295, $state->recovery_count);
        $this->assertSame(4294967295, $state->radio_recovery_count);
        $this->assertTrue($state->recovery_reported_at->equalTo(now()->subSeconds(12)));
        $this->assertNull($state->recovery_observed_at, 'A first lifetime count does not prove a recent restart.');
    }

    public function test_partial_unknown_and_out_of_range_recovery_bundles_are_rejected_without_partial_writes(): void
    {
        $invalid = [
            ['node_id' => 'NODE_2', 'recovery_protocol' => 'watchdog-v1'],
            ['node_id' => 'NODE_2', 'recovery_state' => 'ready'],
            array_replace($this->payload(), ['recovery_protocol' => 'untrusted-v2']),
            array_replace($this->payload(), ['recovery_state' => 'restarted']),
            array_replace($this->payload(), ['reset_reason' => 'remote_command']),
            array_replace($this->payload(), ['recovery_count' => -1]),
            array_replace($this->payload(), ['recovery_count' => 4294967296]),
            array_replace($this->payload(), ['radio_recovery_count' => 4294967296]),
            array_replace($this->payload(), ['radio_recovery_count' => 1.5]),
            array_replace($this->payload(), ['reset_reason' => null]),
            array_replace($this->payload(), ['recovery_count' => null]),
        ];
        foreach ($invalid as $payload) {
            $this->postJson('/api/v1/lora/heartbeat', $payload, $this->headers())->assertUnprocessable();
            $this->assertDatabaseCount('lora_node_states', 0);
        }
    }

    public function test_legacy_heartbeat_remains_accepted_and_cannot_refresh_recovery_advertisement(): void
    {
        $this->heartbeat(['recovery_state' => 'radio_retry'])->assertOk();
        $this->postJson('/api/v1/lora/heartbeat', ['node_id' => 'NODE_2'], $this->headers())->assertOk();
        $state = LoraNodeState::query()->sole();
        foreach (['recovery_protocol', 'recovery_state', 'reset_reason', 'recovery_count',
            'radio_recovery_count', 'recovery_reported_at', 'recovery_observed_at'] as $field) {
            $this->assertNull($state->{$field});
        }
        $node = $this->node();
        $this->assertSame('REACHABLE', $node['status']);
        $this->assertFalse($node['recovery']['reported']);
        $this->assertNull($node['recovery']['badge']);
    }

    public function test_invalid_recovery_row_rolls_back_the_whole_heartbeat_batch(): void
    {
        $this->heartbeat(['recovery_count' => 2])->assertOk();
        $this->postJson('/api/v1/lora/heartbeats', ['nodes' => [
            array_replace($this->payload(), ['recovery_count' => 3]),
            array_replace($this->payload(), ['node_id' => 'NODE_3', 'recovery_count' => -1]),
        ]], $this->headers())->assertUnprocessable();
        $state = LoraNodeState::query()->sole();
        $this->assertSame(2, $state->recovery_count);
        $this->assertNull($state->recovery_observed_at);
    }

    public function test_only_a_known_counter_increase_shows_a_brief_automatic_restart_indicator(): void
    {
        $this->heartbeat(['recovery_count' => 8, 'reset_reason' => 'task_wdt'])->assertOk();
        $this->assertNull($this->node()['recovery']['badge']);
        $this->travel(1)->seconds();
        $this->heartbeat(['recovery_count' => 9, 'reset_reason' => 'software'])->assertOk();
        $observedAt = LoraNodeState::query()->sole()->recovery_observed_at;
        $this->assertSame('Auto restart', $this->node()['recovery']['badge']);
        $this->travel(100)->seconds();
        $this->heartbeat(['recovery_count' => 9])->assertOk();
        $this->assertTrue(LoraNodeState::query()->sole()->recovery_observed_at->equalTo($observedAt));
        $this->assertSame('Auto restart', $this->node()['recovery']['badge']);
        $this->travel(21)->seconds();
        $this->heartbeat(['recovery_count' => 9])->assertOk();
        $this->assertNull($this->node()['recovery']['badge'], 'Repeated heartbeats must not make an old restart recent.');
        $this->heartbeat(['recovery_count' => 0])->assertOk();
        $this->assertNull(LoraNodeState::query()->sole()->recovery_observed_at);
    }

    public function test_stale_recovery_reading_is_not_made_current_by_a_new_sos_or_connection(): void
    {
        $this->heartbeat(['recovery_state' => 'storage_error'])->assertOk();
        $this->assertSame('Storage issue', $this->node()['recovery']['badge']);
        $this->travel(31)->seconds();
        // A separate packet may refresh connection state without recovery telemetry.
        LoraNodeState::query()->sole()->update(['last_seen_at' => now(), 'last_packet_type' => 'SOS']);
        $node = $this->node();
        $this->assertSame('REACHABLE', $node['status']);
        $this->assertSame('Storage issue', $node['recovery']['label']);
        $this->assertFalse($node['recovery']['fresh']);
        $this->assertNull($node['recovery']['badge']);
        $this->actingAs($this->admin())->get('/monitoring/lora-mesh/nodes')->assertOk()
            ->assertSee('Last reading (stale)')->assertDontSee('data-node-recovery=', false);
    }

    public function test_fault_and_ready_reporting_are_independent_of_connection_status_and_never_queue_restart(): void
    {
        foreach (['ready' => null, 'radio_retry' => 'Radio retry', 'limited' => 'Recovery limited',
            'watchdog_error' => 'Watchdog issue', 'storage_error' => 'Storage issue'] as $state => $badge) {
            $this->heartbeat(['recovery_state' => $state])->assertOk();
            $node = $this->node();
            $this->assertSame('REACHABLE', $node['status']);
            $this->assertSame($badge, $node['recovery']['badge']);
        }
        $this->travel(121)->seconds();
        $this->assertSame('UNAVAILABLE', $this->node()['status']);
        $this->assertNull($this->node()['recovery']['badge']);
        $this->assertDatabaseCount('lora_node_restart_commands', 0);
        $this->assertDatabaseCount('incident_reports', 0);
    }

    public function test_admin_expansion_shows_short_diagnostics_and_first_reading_is_not_a_recent_restart(): void
    {
        $this->heartbeat(['recovery_count' => 7, 'radio_recovery_count' => 3, 'reset_reason' => 'brownout'])->assertOk();
        $this->actingAs($this->admin())->get('/monitoring/lora-mesh')->assertOk()
            ->assertSee('Recovery')->assertSee('Last restart')->assertSee('Low voltage')
            ->assertSee('Auto restarts')->assertSee('Radio retries')
            ->assertSee('Current reading')->assertSee('title="Protection reported; connection shown separately.', false)
            ->assertDontSee('data-node-recovery=', false);
        $this->assertSame('Waiting for node update.', app(LoraNodeRestartService::class)->disabledReason(null, null));
        $this->assertFalse($this->node()['restart_available'], 'Recovery reporting must not bypass signed manual-restart capability.');
        $this->assertSame(0, LoraNodeRestartCommand::query()->count());
    }

    public function test_diagnostics_remain_in_the_authorized_admin_monitor(): void
    {
        $this->getJson('/monitoring/lora-mesh/nodes')->assertUnauthorized();
        $civilian = User::factory()->create(['role' => 'civilian', 'is_admin' => false, 'account_verified_at' => now()]);
        $this->actingAs($civilian)->getJson('/monitoring/lora-mesh/nodes')->assertForbidden();
    }

    private function payload(): array
    {
        return ['node_id' => 'NODE_2', 'packet_type' => 'HB', 'recovery_protocol' => 'watchdog-v1',
            'recovery_state' => 'ready', 'reset_reason' => 'power_on', 'recovery_count' => 0,
            'radio_recovery_count' => 0];
    }

    private function heartbeat(array $overrides = [])
    {
        return $this->postJson('/api/v1/lora/heartbeat', array_replace($this->payload(), $overrides), $this->headers());
    }

    private function headers(): array
    {
        return ['X-STITCH-LORA-TOKEN' => 'recovery-fixture-token'];
    }

    private function node(): array
    {
        return app(LoraMeshNodeDirectory::class)->all()->firstWhere('sender_id', 'NODE_2');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_admin' => true]);
    }
}
