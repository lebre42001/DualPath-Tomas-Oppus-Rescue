<?php

namespace Tests\Feature;

use App\Models\IncidentReport;
use App\Models\User;
use App\Services\TextAnalysisWorkerHealth;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminProcessingStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai_text.mode' => 'MODEL_ADVISORY', 'services.ai_text.enabled' => true]);
    }

    public function test_only_active_admin_accounts_can_read_processing_status(): void
    {
        $url = route('admin.processing-status');
        $this->getJson($url)->assertUnauthorized();
        foreach (['civilian', 'responder'] as $role) {
            $user = User::factory()->create(['role' => $role, 'is_admin' => false, 'account_verified_at' => now()]);
            $this->actingAs($user)->getJson($url)->assertRedirect(route('dashboard'))
                ->assertDontSee('worker_last_seen_at');
        }
        $this->actingAs($this->admin())->getJson($url)->assertStatus(503)->assertJsonPath('status', 'worker_unavailable');
    }

    public function test_reading_status_never_creates_a_healthy_worker_heartbeat(): void
    {
        $this->actingAs($this->admin());
        $this->getJson(route('admin.processing-status'))->assertStatus(503);
        $this->getJson(route('admin.processing-status'))->assertStatus(503)->assertJsonPath('worker_last_seen_at', null);
        $this->assertDatabaseCount('cache', 0);
    }

    public function test_database_ai_text_loop_is_shared_throttled_and_expires_without_worker_activity(): void
    {
        // Dispatch the framework event, exercising the registered Queue::looping listener.
        Event::dispatch(new Looping('database', 'default'));
        Event::dispatch(new Looping('sync', 'ai-text'));
        $this->assertDatabaseCount('cache', 0);
        Event::dispatch(new Looping('database', 'ai-text'));
        $initial = DB::table('cache')->sole();
        $this->actingAs($this->admin())->getJson(route('admin.processing-status'))
            ->assertOk()->assertJsonPath('status', 'healthy')->assertJsonPath('worker_last_seen_seconds_ago', 0)
            ->assertHeader('Cache-Control', 'max-age=0, no-cache, no-store, private');
        $this->travel(14)->seconds();
        Event::dispatch(new Looping('database', 'ai-text'));
        $this->assertSame($initial->value, DB::table('cache')->sole()->value);
        $this->assertSame($initial->expiration, DB::table('cache')->sole()->expiration);
        $this->travel(1)->seconds();
        Event::dispatch(new Looping('database', 'ai-text'));
        $this->assertNotSame($initial->value, DB::table('cache')->sole()->value);
        // A separately resolved reader uses the database record, not process memory/file cache.
        $this->assertSame('healthy', (new TextAnalysisWorkerHealth)->snapshot()['status']);
        $this->travel(91)->seconds();
        $this->getJson(route('admin.processing-status'))->assertStatus(503)
            ->assertJsonPath('status', 'worker_unavailable')->assertJsonPath('worker_last_seen_at', null);
    }

    public function test_admin_only_aggregates_are_limited_to_advisory_queue_without_report_or_host_details(): void
    {
        Event::dispatch(new Looping('database', 'ai-text'));
        $this->pendingReport(now()->subSeconds(65));
        $this->pendingReport(now()->subSeconds(20));
        foreach (['ai-text', 'default'] as $queue) {
            DB::table('jobs')->insert(['queue' => $queue, 'payload' => 'private-payload', 'attempts' => 0,
                'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
            DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database',
                'queue' => $queue, 'payload' => 'private-payload', 'exception' => 'private-host-and-exception', 'failed_at' => now()]);
        }
        $response = $this->actingAs($this->admin())->getJson(route('admin.processing-status'))->assertOk()
            ->assertJsonPath('queued', 1)->assertJsonPath('failed', 1)->assertJsonPath('oldest_pending_age_seconds', 65)
            ->assertDontSee('private-payload')->assertDontSee('private-host-and-exception')->assertDontSee('Private incident');
        $this->assertSame(['status', 'worker_last_seen_at', 'worker_last_seen_seconds_ago', 'queued', 'failed', 'oldest_pending_age_seconds'], array_keys($response->json()));
    }

    public function test_disabled_advisory_ai_is_reported_explicitly_without_inventing_a_worker(): void
    {
        $this->actingAs($this->admin());
        config(['services.ai_text.mode' => 'MANUAL_ONLY']);
        $this->getJson(route('admin.processing-status'))->assertOk()->assertJsonPath('status', 'disabled')
            ->assertJsonPath('worker_last_seen_at', null);
        config(['services.ai_text.mode' => 'MODEL_ADVISORY', 'services.ai_text.enabled' => false]);
        $this->getJson(route('admin.processing-status'))->assertOk()->assertJsonPath('status', 'disabled');
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_admin' => true]);
    }

    private function pendingReport($at): void
    {
        $report = IncidentReport::query()->create(['report_code' => 'HEALTH-'.Str::uuid(), 'reporter_name' => 'Private incident reporter',
            'description' => 'Private incident details.', 'incident_type' => 'Road Accident', 'location_text' => 'Private location',
            'transmission_type' => 'online', 'status' => 'received', 'ai_source' => 'text_review', 'ai_status' => 'pending']);
        $report->forceFill(['created_at' => $at])->save();
    }
}
