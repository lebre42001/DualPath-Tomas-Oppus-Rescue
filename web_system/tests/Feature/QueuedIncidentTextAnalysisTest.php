<?php

namespace Tests\Feature;

use App\Events\IncidentFeedUpdated;
use App\Jobs\AnalyzeIncidentDescription;
use App\Jobs\AnalyzeLoraDescription;
use App\Models\IncidentReport;
use App\Models\User;
use App\Services\AiTextSeverityClient;
use App\Services\IncidentTextAnalysisQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\RunsTextAnalysisQueue;
use Tests\TestCase;

class QueuedIncidentTextAnalysisTest extends TestCase
{
    use RefreshDatabase, RunsTextAnalysisQueue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.ai_text.mode' => 'MODEL_ADVISORY', 'services.ai_text.enabled' => true,
            'services.ai_text.allow_experimental' => true, 'services.ai_text.url' => 'http://text-ai.test',
            'services.lora_ingest.token' => 'queue-test-token', 'queue.default' => 'sync']);
        Event::fake([IncidentFeedUpdated::class]);
        Http::preventStrayRequests();
        Storage::fake();
    }

    public function test_civilian_is_received_and_alerted_before_inference_and_retry_does_not_duplicate_job(): void
    {
        $civilian = User::factory()->create(['role' => 'civilian', 'is_admin' => false, 'account_verified_at' => now()]);
        $input = $this->input($civilian);
        $this->actingAs($civilian)->postJson(route('reports.store'), $input)->assertCreated()->assertJsonPath('received', true);
        $report = IncidentReport::query()->sole();
        $this->assertSame('received', $report->status);
        $this->assertSame('pending', $report->ai_status);
        $this->assertNull($report->ai_processed_at);
        $this->assertTrue($report->ai_review_required);
        $this->assertDatabaseHas('jobs', ['queue' => 'ai-text', 'attempts' => 0]);
        $payload = DB::table('jobs')->value('payload');
        $this->assertStringNotContainsString($input['description'], $payload);
        $this->assertStringNotContainsString($civilian->email, $payload);
        Http::assertNothingSent();
        Event::assertDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'created');
        $this->postJson(route('reports.store'), $input)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('jobs', 1);

        Http::fake(['text-ai.test/predict/text' => Http::response($this->prediction())]);
        $this->runTextAnalysisQueue();
        $report->refresh();
        $this->assertSame('complete', $report->ai_status);
        $this->assertSame('Critical', $report->ai_suggested_severity);
        $this->assertNull($report->operational_severity);
        $this->assertTrue($report->ai_review_required);
        $this->assertSame('received', $report->status);
        $this->assertCount(1, Event::dispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'created'));
        Event::assertDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'ai_suggestion');
        Http::assertSentCount(1);
    }

    public function test_lora_queue_and_receipt_are_atomic_and_duplicates_never_add_work(): void
    {
        $payload = ['sender_id' => 'NODE_2', 'sequence' => 'bounded-queue-1',
            'incident_type' => 'Road Accident', 'description' => 'A motorbike collided with a car.'];
        $headers = ['X-STITCH-LORA-TOKEN' => 'queue-test-token'];
        $this->postJson('/api/v1/lora/alerts', $payload, $headers)->assertCreated();
        $this->postJson('/api/v1/lora/alerts', $payload, $headers)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('jobs', 1);
        $this->assertDatabaseCount('incident_reports', 1);
        Http::assertNothingSent();
    }

    public function test_report_transaction_rollback_also_removes_queued_analysis(): void
    {
        try {
            DB::transaction(function (): void {
                $report = $this->pending();
                app(IncidentTextAnalysisQueue::class)->enqueue($report);
                $this->assertDatabaseCount('jobs', 1);
                throw new \RuntimeException('rollback-fixture');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('rollback-fixture', $exception->getMessage());
        }
        $this->assertDatabaseCount('incident_reports', 0);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_queue_failure_keeps_received_report_and_auditable_admin_review_state(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('private-queue-error'));
        $civilian = User::factory()->create(['role' => 'civilian', 'is_admin' => false, 'account_verified_at' => now()]);
        $this->actingAs($civilian)->postJson(route('reports.store'), $this->input($civilian))
            ->assertCreated()->assertJsonPath('received', true)->assertDontSee('private-queue-error');
        $report = IncidentReport::query()->sole();
        $this->assertSame('received', $report->status);
        $this->assertSame('needs_review', $report->ai_status);
        $this->assertTrue($report->ai_review_required);
        Storage::assertExists($report->evidence_path);
        Storage::assertExists($report->reporter_selfie_path);
        Event::assertDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'created');
    }

    public function test_unavailable_ai_retries_only_three_times_then_leaves_report_for_admin(): void
    {
        $report = $this->pending();
        app(IncidentTextAnalysisQueue::class)->enqueue($report);
        Http::fake(['text-ai.test/predict/text' => Http::response(['detail' => 'private-worker-error'], 503)]);
        $this->runTextAnalysisQueue();
        Http::assertSentCount(3);
        $report->refresh();
        $this->assertSame('received', $report->status);
        $this->assertSame('needs_review', $report->ai_status);
        $this->assertNull($report->severity);
        $this->assertTrue($report->ai_review_required);
        $this->assertStringNotContainsString('private-worker-error', $report->ai_summary);
        $this->assertDatabaseCount('failed_jobs', 0);
        Event::assertNotDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'created');
    }

    public function test_successful_delivery_is_idempotent_even_if_same_job_runs_twice(): void
    {
        $report = $this->pending();
        $job = $this->job($report);
        Http::fake(['text-ai.test/predict/text' => Http::response($this->prediction())]);
        $job->handle(app(AiTextSeverityClient::class));
        $job->handle(app(AiTextSeverityClient::class));
        Http::assertSentCount(1);
        $this->assertCount(1, $report->fresh()->coordination_log);
        $this->assertCount(1, Event::dispatched(IncidentFeedUpdated::class));
    }

    public function test_transient_failure_recovers_on_retry_without_an_extra_arrival_alert(): void
    {
        $report = $this->pending();
        app(IncidentTextAnalysisQueue::class)->enqueue($report);
        Http::fakeSequence('text-ai.test/predict/text')->push([], 503)->push($this->prediction());
        $this->runTextAnalysisQueue();
        Http::assertSentCount(2);
        $this->assertSame('complete', $report->fresh()->ai_status);
        $this->assertCount(1, $report->fresh()->coordination_log);
        $this->assertCount(1, Event::dispatched(IncidentFeedUpdated::class));
        Event::assertNotDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'created');
    }

    public function test_input_edited_before_worker_runs_or_deleted_report_is_never_analyzed(): void
    {
        foreach (['description' => 'Edited condition.', 'incident_type' => 'Fire Incident'] as $field => $value) {
            $report = $this->pending();
            $job = $this->job($report);
            $report->update([$field => $value]);
            $job->handle(app(AiTextSeverityClient::class));
            $this->assertSame($value, $report->fresh()->{$field});
            $this->assertNull($report->fresh()->severity);
        }
        $report = $this->pending();
        $job = $this->job($report);
        $report->delete();
        $job->handle(app(AiTextSeverityClient::class));
        Http::assertNothingSent();
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_concurrent_admin_decision_and_notes_win_over_slow_analysis(): void
    {
        $report = $this->pending();
        Http::fake(function () use ($report) {
            $report->update(['ai_source' => 'human_responder', 'ai_status' => 'complete',
                'severity' => 'Serious', 'ai_review_required' => false, 'status' => 'responding',
                'response_notes' => 'Responder assigned by the monitoring officer.',
                'coordination_log' => [['label' => 'Officer assessment', 'actor_name' => 'Officer']]]);

            return Http::response($this->prediction());
        });
        $this->job($report)->handle(app(AiTextSeverityClient::class));
        $report->refresh();
        $this->assertSame('Serious', $report->operational_severity);
        $this->assertSame('responding', $report->status);
        $this->assertSame('Responder assigned by the monitoring officer.', $report->response_notes);
        $this->assertSame('Officer assessment', $report->coordination_log[0]['label']);
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_input_edited_during_inference_cannot_receive_stale_scores(): void
    {
        $report = $this->pending();
        Http::fake(function () use ($report) {
            $report->update(['description' => 'Updated condition from the officer.']);

            return Http::response($this->prediction());
        });
        $this->job($report)->handle(app(AiTextSeverityClient::class));
        $this->assertSame('Updated condition from the officer.', $report->fresh()->description);
        $this->assertNull($report->fresh()->ai_probabilities);
        $this->assertNull($report->fresh()->severity);
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_terminal_worker_failure_is_safe_and_cannot_override_newer_human_review(): void
    {
        $report = $this->pending();
        $job = $this->job($report);
        $job->failed(new \RuntimeException('private-timeout-detail'));
        $this->assertSame('needs_review', $report->fresh()->ai_status);
        $this->assertNull($report->fresh()->ai_error_message);
        $report->update(['ai_source' => 'human_responder', 'severity' => 'Minor', 'ai_status' => 'complete']);
        $job->failed(new \RuntimeException('second-private-detail'));
        $this->assertSame('Minor', $report->fresh()->operational_severity);
    }

    public function test_disabled_mode_while_job_waits_makes_no_remote_request_and_legacy_job_still_works(): void
    {
        $report = $this->pending();
        config(['services.ai_text.mode' => 'MANUAL_ONLY']);
        $this->job($report)->handle(app(AiTextSeverityClient::class));
        $this->assertSame('manual_only', $report->fresh()->ai_source);
        Http::assertNothingSent();
        config(['services.ai_text.mode' => 'MODEL_ADVISORY']);
        $report = $this->pending(['transmission_type' => 'lora']);
        Http::fake(['text-ai.test/predict/text' => Http::response($this->prediction())]);
        (new AnalyzeLoraDescription($report->id))->handle(app(AiTextSeverityClient::class));
        $this->assertSame('complete', $report->fresh()->ai_status);
    }

    private function pending(array $extra = []): IncidentReport
    {
        return IncidentReport::query()->create([...[
            'report_code' => 'QUEUE-'.Str::uuid(), 'reporter_name' => 'Queue fixture',
            'incident_type' => 'Road Accident', 'description' => 'A driver is unresponsive after a collision.',
            'location_text' => 'Fixture road', 'transmission_type' => 'online', 'status' => 'received',
            'ai_source' => 'text_review', 'ai_status' => 'pending', 'ai_review_required' => true,
        ], ...$extra]);
    }

    private function job(IncidentReport $report): AnalyzeIncidentDescription
    {
        return new AnalyzeIncidentDescription($report->id, hash('sha256', $report->description), hash('sha256', $report->incident_type));
    }

    private function input(User $civilian): array
    {
        return ['description' => 'A driver is unresponsive after a collision.', 'incident_type' => 'Road Accident',
            'location_text' => 'Fixture road', 'latitude' => 10.3, 'longitude' => 124.98,
            'evidence' => UploadedFile::fake()->image('scene.jpg', 640, 480),
            ...$this->verifiedSelfie(UploadedFile::fake()->image('selfie.jpg', 640, 480), $civilian)];
    }

    private function prediction(): array
    {
        return ['assessment_method' => 'trained_model', 'severity' => 'critical', 'predicted_label' => 'critical', 'confidence' => .91,
            'probabilities' => ['minor' => .02, 'serious' => .05, 'critical' => .91, 'needs_review' => .02],
            'responder_review_required' => true, 'status' => 'complete', 'summary' => 'Fixture assessment.',
            'model_name' => 'fixture-model', 'model_version' => 'fixture-v1', 'deployment_status' => 'experimental'];
    }
}
