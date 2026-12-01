<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\IncidentReport;
use App\Services\AiTrainingFeedbackRecorder;
use App\Support\CivilianSeverityAssessment;
use App\Support\IncidentFeedBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class IncidentSeverityReviewController extends Controller
{
    public function __invoke(Request $request, IncidentReport $incidentReport): RedirectResponse|JsonResponse
    {
        abort_unless($request->user()?->is_admin, 403);

        $validated = $request->validate([
            'severity_review_label' => ['required', Rule::in(['minor', 'serious', 'critical', 'needs_review'])],
            'severity_review_notes' => ['required', 'string', 'max:1000'],
            'severity_public_note' => ['nullable', 'string', 'max:500'],
            'approve_ai_training' => ['sometimes', 'boolean'],
            'training_language' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', Rule::in(['en', 'tl', 'ceb', 'mixed'])],
            'training_description_sha256' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', 'string', 'size:64'],
            'training_incident_type' => [Rule::requiredIf($request->boolean('approve_ai_training')), 'nullable', 'string', 'max:80'],
        ], [
            'severity_review_label.required' => 'Choose a severity or Needs review after reading the description.',
            'severity_review_notes.required' => 'Explain what in the description supports your review, or what information is missing.',
        ]);

        $report = DB::transaction(function () use ($request, $incidentReport, $validated): IncidentReport {
            $report = IncidentReport::query()->lockForUpdate()->findOrFail($incidentReport->id);
            if ($request->boolean('approve_ai_training')) {
                abort_if(! hash_equals(hash('sha256', (string) $report->description), $validated['training_description_sha256'])
                    || (string) $report->incident_type !== $validated['training_incident_type'],
                    409, 'The description or category changed. Refresh and review the current report before approving training.');
            }
            $label = $validated['severity_review_label'];
            $needsReview = $label === 'needs_review';
            $severity = $needsReview ? null : ucfirst($label);
            $display = $needsReview ? 'Needs review' : $severity;
            $aiSuggestion = CivilianSeverityAssessment::aiSnapshotForReview($report);
            $reviewMethod = ! IncidentReport::manualOnlyMode() && $aiSuggestion && $aiSuggestion['label'] !== 'needs_review'
                ? ($label === $aiSuggestion['label'] ? 'confirmed_ai' : 'corrected_ai')
                : 'human_assessment';
            $log = $report->coordination_log ?? [];
            $log[] = [
                'label' => 'Description severity review: '.$display,
                'actor_name' => $request->user()->name,
                'actor_id' => $request->user()->id,
                'actor_role' => 'Admin',
                'status' => $report->status,
                'review_scope' => 'description_only',
                'reviewed_label' => $label,
                'reviewed_severity' => $display,
                'review_notes' => $validated['severity_review_notes'],
                'public_note' => $validated['severity_public_note'] ?? null,
                'review_method' => $reviewMethod,
                'ai_suggestion' => $aiSuggestion,
                'description_sha256' => hash('sha256', (string) $report->description),
                'previous_severity' => $report->severity_display,
                'previous_stored_severity' => $report->severity,
                'previous_ai_source' => $report->ai_source,
                'previous_ai_summary' => $report->ai_summary,
                'previous_ai_confidence' => $report->ai_confidence,
                'previous_ai_probabilities' => $report->ai_probabilities,
                'previous_ai_model_name' => $report->ai_model_name,
                'previous_ai_model_version' => $report->ai_model_version,
                'historical_ai_data_label' => $report->isLegacyUnreviewedTextSuggestion()
                    ? 'Legacy AI suggestion; audit only; not used for responder severity.' : null,
                'occurred_at' => now()->toIso8601String(),
            ];

            app(AiTrainingFeedbackRecorder::class)->record(
                $report, $request->user(), $log[array_key_last($log)],
                $request->boolean('approve_ai_training'), $validated['training_language'] ?? null,
            );

            $report->update([
                'severity' => $severity,
                'ai_source' => 'human_responder',
                'ai_status' => $needsReview ? 'needs_review' : 'complete',
                'ai_review_required' => $needsReview,
                'ai_summary' => $needsReview
                    ? 'An admin reviewed the description but could not assign a supported severity. More information is required.'
                    : 'An admin reviewed the submitted description and assigned severity: '.$severity.'.',
                'ai_confidence' => null,
                'ai_probabilities' => null,
                'ai_model_name' => null,
                'ai_model_version' => null,
                'ai_processed_at' => null,
                'ai_error_message' => null,
                'coordination_log' => $log,
            ]);

            return $report;
        });

        IncidentFeedBroadcaster::dispatch($report, 'severity_reviewed');

        if ($request->expectsJson()) {
            $report->loadMissing(['reporter', 'assignedResponder']);
            // A successful save renders the committed assessment, rather than
            // replaying an earlier validation redirect's input or consent.
            $session = $request->hasSession() ? $request->session() : null;
            $hadOldInput = $session?->has('_old_input') ?? false;
            $oldInput = $session?->get('_old_input');
            $session?->forget('_old_input');
            try {
                return response()->json([
                    'report_id' => $report->id,
                    'message' => 'Assessment saved.',
                    'current_severity_category' => $report->current_severity_category,
                    'analysis_html' => view('reports.partials.ai-analysis', ['report' => $report])->render(),
                    'compact_html' => view('reports.partials.ai-analysis', ['report' => $report, 'compact' => true])->render(),
                    'review_html' => view('reports.partials.severity-review-form', ['report' => $report])->render(),
                    'simple_review_html' => view('reports.partials.severity-review-form', ['report' => $report, 'simplifiedReview' => true])->render(),
                ], 200, ['Cache-Control' => 'private, no-store']);
            } finally {
                if ($hadOldInput) {
                    $session->put('_old_input', $oldInput);
                }
            }
        }

        return back()->with('status', 'Assessment saved.')->with('ai_review_report_id', $report->id);
    }
}
