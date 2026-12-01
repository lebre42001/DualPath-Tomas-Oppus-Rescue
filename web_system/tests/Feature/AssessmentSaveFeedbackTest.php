<?php

namespace Tests\Feature;

use App\Events\IncidentFeedUpdated;
use App\Models\AiTrainingFeedback;
use App\Models\IncidentReport;
use App\Models\IncidentReportAudit;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AssessmentSaveFeedbackTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['services.ai_text.mode' => 'MODEL_ADVISORY', 'services.ai_text.enabled' => false,
            'services.routing.enabled' => false, 'ai_learning.enabled' => false]);
        Event::fake([IncidentFeedUpdated::class]);
        Http::preventStrayRequests();
    }

    public static function channels(): array
    {
        return ['online' => ['online'], 'lora' => ['lora']];
    }

    private function report(string $channel = 'online'): IncidentReport
    {
        return IncidentReport::query()->create([
            'report_code' => 'SAVE-FEEDBACK-'.strtoupper($channel), 'reporter_name' => 'Synthetic Sender',
            'incident_type' => 'Road Accident', 'description' => 'A collision beside the bridge.', 'location_text' => 'Bridge entrance',
            'status' => 'received', 'severity' => 'Critical', 'transmission_type' => $channel,
            'channel' => $channel === 'lora' ? 'LoRa Mesh' : 'Internet', 'lora_sender_id' => $channel === 'lora' ? 'NODE_2' : null,
            'ai_source' => 'text_model', 'ai_status' => 'complete', 'ai_review_required' => true,
            'ai_model_name' => 'Synthetic text model', 'ai_confidence' => 90,
            'ai_probabilities' => ['minor' => .02, 'serious' => .03, 'critical' => .9, 'needs_review' => .05],
        ])->fresh();
    }

    private function input(IncidentReport $report): array
    {
        return ['severity_review_report_id' => $report->id, 'severity_review_label' => 'serious',
            'severity_review_notes' => 'The submitted description supports a serious injury.',
            'severity_public_note' => 'An administrator reviewed the reported injury.'];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);

        return new DOMXPath($document);
    }

    #[DataProvider('channels')]
    public function test_admin_receives_committed_assessment_fragments_without_changing_rescue_status(string $channel): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $report = $this->report($channel);
        $response = $this->actingAs($admin)->postJson(route('reports.severity-review', $report), $this->input($report))
            ->assertOk()->assertJsonPath('report_id', $report->id)->assertJsonPath('message', 'Assessment saved.')
            ->assertJsonPath('current_severity_category', 'Serious')
            ->assertJsonStructure(['analysis_html', 'compact_html', 'review_html', 'simple_review_html']);
        $report->refresh();
        $this->assertSame('Serious', $report->severity);
        $this->assertSame('human_responder', $report->ai_source);
        $this->assertSame('received', $report->status);
        $this->assertNull($report->lora_ack_queued_at);
        $this->assertSame('unverified', $report->lora_verification);
        $this->assertSame($this->input($report)['severity_review_notes'], $report->description_severity_review['review_notes']);
        $this->assertSame($admin->id, $report->description_severity_review['actor_id']);
        $this->assertFalse(AiTrainingFeedback::query()->sole()->approved_for_training);
        $this->assertSame(1, IncidentReportAudit::query()->where('incident_report_id', $report->id)->where('action', 'severity_review')->count());
        Event::assertDispatched(IncidentFeedUpdated::class, fn ($event) => $event->action === 'severity_reviewed' && $event->report->severity === 'Serious');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        foreach (['review_html' => 'full', 'simple_review_html' => 'simple'] as $field => $mode) {
            $xpath = $this->xpath($response->json($field));
            $this->assertSame($mode, $xpath->query('//*[@data-severity-review-for]')->item(0)->getAttribute('data-severity-review-mode'));
            $this->assertSame('serious', $xpath->query('//select[@name="severity_review_label"]/option[@selected]')->item(0)->getAttribute('value'));
            $this->assertSame($report->description_severity_review['review_notes'], $xpath->query('//textarea[@name="severity_review_notes"]')->item(0)->textContent);
            $this->assertSame(0, $xpath->query('//form//form')->length);
        }
        $this->assertStringContainsString('Serious', $response->json('analysis_html'));
        $this->assertStringContainsString('Serious', $response->json('compact_html'));
        Http::assertNothingSent();
    }

    public function test_json_success_does_not_repaint_old_failed_values_or_training_approval(): void
    {
        $report = $this->report();
        $admin = User::factory()->create(['role' => 'admin', 'is_admin' => true]);
        $old = [...$this->input($report), 'severity_review_label' => 'minor', 'severity_review_notes' => 'Old failed note.',
            'severity_public_note' => 'Old sender explanation.', 'approve_ai_training' => '1', 'training_language' => 'ceb',
            'training_description_sha256' => hash('sha256', $report->description), 'training_incident_type' => $report->incident_type];
        $response = $this->actingAs($admin)->withSession(['_old_input' => $old])
            ->postJson(route('reports.severity-review', $report), $this->input($report))->assertOk();
        foreach (['review_html', 'simple_review_html'] as $field) {
            $xpath = $this->xpath($response->json($field));
            $this->assertSame('serious', $xpath->query('//select[@name="severity_review_label"]/option[@selected]')->item(0)->getAttribute('value'));
            $this->assertSame($this->input($report)['severity_review_notes'], $xpath->query('//textarea[@name="severity_review_notes"]')->item(0)->textContent);
            $this->assertSame($this->input($report)['severity_public_note'], $xpath->query('//textarea[@name="severity_public_note"]')->item(0)->textContent);
            $this->assertFalse($xpath->query('//input[@name="approve_ai_training"]')->item(0)->hasAttribute('checked'));
            $this->assertSame(0, $xpath->query('//select[@name="training_language"]/option[@selected]')->length);
            $this->assertSame(hash('sha256', $report->description), $xpath->query('//input[@name="training_description_sha256"]')->item(0)->getAttribute('value'));
        }
    }

    public function test_json_missing_required_fields_returns_errors_without_writing_any_review(): void
    {
        $report = $this->report();
        $original = $report->getRawOriginal();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]))
            ->postJson(route('reports.severity-review', $report), ['severity_review_label' => '', 'severity_review_notes' => ''])
            ->assertUnprocessable()->assertInvalid(['severity_review_label', 'severity_review_notes'])
            ->assertJsonMissingPath('simple_review_html');
        $this->assertSame($original, $report->fresh()->getRawOriginal());
        $this->assertDatabaseCount('ai_training_feedback', 0);
        $this->assertDatabaseCount('incident_report_audits', 0);
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_stale_training_approval_returns_conflict_without_saving_the_assessment(): void
    {
        $report = $this->report();
        $original = $report->getRawOriginal();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]))
            ->postJson(route('reports.severity-review', $report), [...$this->input($report), 'approve_ai_training' => true,
                'training_language' => 'en', 'training_description_sha256' => hash('sha256', 'An older report description.'),
                'training_incident_type' => $report->incident_type])->assertStatus(409)->assertJsonMissingPath('simple_review_html');
        $this->assertSame($original, $report->fresh()->getRawOriginal());
        $this->assertDatabaseCount('ai_training_feedback', 0);
        $this->assertDatabaseCount('incident_report_audits', 0);
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_guests_and_non_admin_accounts_cannot_save_assessments(): void
    {
        $report = $this->report();
        $original = $report->getRawOriginal();
        $url = route('reports.severity-review', $report);
        $this->postJson($url, $this->input($report))->assertUnauthorized();
        foreach (['civilian', 'responder'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'is_admin' => false]))
                ->postJson($url, $this->input($report))->assertForbidden();
        }
        $this->assertSame($original, $report->fresh()->getRawOriginal());
        $this->assertDatabaseCount('ai_training_feedback', 0);
        $this->assertDatabaseCount('incident_report_audits', 0);
        Event::assertNotDispatched(IncidentFeedUpdated::class);
    }

    public function test_regular_form_keeps_redirect_and_reopen_behavior_with_a_short_saved_message(): void
    {
        $report = $this->report();
        $this->actingAs(User::factory()->create(['role' => 'admin', 'is_admin' => true]))
            ->from(route('monitoring'))->post(route('reports.severity-review', $report), $this->input($report))
            ->assertRedirect(route('monitoring'))->assertSessionHas('status', 'Assessment saved.')
            ->assertSessionHas('ai_review_report_id', $report->id)->assertSessionHasNoErrors();
        $this->assertSame('Serious', $report->fresh()->severity);
        $this->assertSame('received', $report->fresh()->status);
    }
}
