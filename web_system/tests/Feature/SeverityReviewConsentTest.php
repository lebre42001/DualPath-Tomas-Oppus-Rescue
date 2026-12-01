<?php

namespace Tests\Feature;

use App\Models\IncidentReport;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SeverityReviewConsentTest extends TestCase
{
    use RefreshDatabase;

    public static function consentContexts(): array
    {
        $cases = [];
        foreach ([false, true] as $simple) {
            foreach (['matching', 'changed_description', 'changed_type', 'missing_hash', 'missing_type'] as $context) {
                $cases[($simple ? 'simple' : 'full').'_'.$context] = [$simple, $context];
            }
        }

        return $cases;
    }

    #[DataProvider('consentContexts')]
    public function test_old_training_consent_is_restored_only_for_the_exact_reviewed_text_and_incident_type(bool $simple, string $context): void
    {
        $report = IncidentReport::query()->create([
            'report_code' => 'CONSENT-CONTEXT', 'reporter_name' => 'Synthetic Reviewer Fixture', 'incident_type' => 'Road Accident',
            'description' => 'The current incident description.', 'location_text' => 'Bridge',
            'severity' => null, 'status' => 'received', 'transmission_type' => 'online', 'channel' => 'Internet',
        ]);
        $old = [
            'severity_review_report_id' => $report->id,
            'severity_review_label' => 'serious',
            'severity_review_notes' => 'Preserved internal review note.',
            'severity_public_note' => 'Preserved sender explanation.',
            'approve_ai_training' => '1', 'training_language' => 'ceb',
            'training_description_sha256' => hash('sha256', (string) $report->description),
            'training_incident_type' => $report->incident_type,
        ];
        if ($context === 'changed_description') {
            $old['training_description_sha256'] = hash('sha256', 'An older description.');
        } elseif ($context === 'changed_type') {
            $old['training_incident_type'] = 'Fire Incident';
        } elseif ($context === 'missing_hash') {
            unset($old['training_description_sha256']);
        } elseif ($context === 'missing_type') {
            unset($old['training_incident_type']);
        }

        $session = app('session')->driver();
        $session->start();
        $session->put('_old_input', $old);
        $request = Request::create('/reports');
        $request->setLaravelSession($session);
        $this->app->instance('request', $request);

        $html = view('reports.partials.severity-review-form', [
            'report' => $report, 'simplifiedReview' => $simple, 'errors' => new ViewErrorBag,
        ])->render();
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new DOMXPath($document);
        $checkbox = $xpath->query('//input[@name="approve_ai_training"]')->item(0);
        $selectedLanguage = $xpath->query('//select[@name="training_language"]/option[@selected]');
        $matching = $context === 'matching';

        $this->assertSame($matching, $checkbox->hasAttribute('checked'));
        $this->assertSame($matching ? 1 : 0, $selectedLanguage->length);
        if ($matching) {
            $this->assertSame('ceb', $selectedLanguage->item(0)->getAttribute('value'));
        }
        $this->assertSame($matching ? 0 : 1, $xpath->query('//*[@data-training-review-required]')->length);
        $this->assertSame(hash('sha256', (string) $report->description), $xpath->query('//input[@name="training_description_sha256"]')->item(0)->getAttribute('value'));
        $this->assertSame('Road Accident', $xpath->query('//input[@name="training_incident_type"]')->item(0)->getAttribute('value'));
        $this->assertSame('Preserved internal review note.', $xpath->query('//textarea[@name="severity_review_notes"]')->item(0)->textContent);
        $this->assertSame('Preserved sender explanation.', $xpath->query('//textarea[@name="severity_public_note"]')->item(0)->textContent);
        $this->assertSame('serious', $xpath->query('//select[@name="severity_review_label"]/option[@selected]')->item(0)->getAttribute('value'));
        $this->assertSame($simple ? 'simple' : 'full', $xpath->query('//*[@data-severity-review-mode]')->item(0)->getAttribute('data-severity-review-mode'));
        $this->assertSame(0, $xpath->query('//form//form')->length);
        if ($simple) {
            $this->assertSame(1, $xpath->query('//details[@open][summary="AI training"]')->length);
        }
    }
}
