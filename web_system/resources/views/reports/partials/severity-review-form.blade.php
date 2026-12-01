@php
    $simplifiedReview = $simplifiedReview ?? false;
    $textReview = $report->description_severity_review;
    $savedAiSuggestion = $textReview['ai_suggestion'] ?? null;
    $currentAiSuggestion = ! \App\Models\IncidentReport::manualOnlyMode()
        && in_array($report->ai_source, ['text_model', 'text_model_experimental', 'text_rule_advisory'], true)
        && $report->ai_status === 'complete'
        && in_array($report->severity, ['Minor', 'Serious', 'Critical'], true);
    $reviewAiSuggestion = \App\Models\IncidentReport::manualOnlyMode() ? null : ($currentAiSuggestion ? [
        'label' => strtolower($report->severity),
        'model_name' => $report->ai_model_name,
        'model_score' => $report->ai_confidence,
        'summary' => $report->ai_summary,
    ] : $savedAiSuggestion);
    $isSubmittedReview = (string) old('severity_review_report_id') === (string) $report->id;
    $modelAbstained = ! \App\Models\IncidentReport::manualOnlyMode()
        && $report->ai_source === 'text_review' && $report->ai_status === 'needs_review'
        && filled($report->ai_model_name);
    $selectedReview = $isSubmittedReview ? old('severity_review_label', '') : ($textReview['reviewed_label'] ?? $reviewAiSuggestion['label'] ?? $report->ai_top_category['key'] ?? '');
    $scoreBreakdown = $savedAiSuggestion['model_probabilities'] ?? $textReview['previous_ai_probabilities']
        ?? ($currentAiSuggestion || $modelAbstained ? $report->ai_probabilities : null);
    $scoreBreakdown = \App\Models\IncidentReport::manualOnlyMode() ? null : $scoreBreakdown;
    $publicNote = $isSubmittedReview ? old('severity_public_note') : ($textReview['public_note'] ?? '');
    $publicNoteOpen = filled($publicNote) || ($isSubmittedReview && $errors->has('severity_public_note'));
    $currentTrainingDescriptionHash = hash('sha256', (string) $report->description);
    $trainingInputMatches = $isSubmittedReview
        && is_string(old('training_description_sha256'))
        && hash_equals($currentTrainingDescriptionHash, old('training_description_sha256'))
        && is_string(old('training_incident_type'))
        && (string) $report->incident_type === old('training_incident_type');
    $trainingNeedsReview = $isSubmittedReview && (old('approve_ai_training') || filled(old('training_language')))
        && ! $trainingInputMatches;
    $trainingOpen = $isSubmittedReview && (old('approve_ai_training') || filled(old('training_language'))
        || $errors->hasAny(['approve_ai_training', 'training_language', 'training_description_sha256', 'training_incident_type']));
    $assessmentState = $isSubmittedReview ? 'unsaved' : ($textReview ? 'saved' : '');
    $assessmentBaseline = [
        'severity_review_label' => $textReview['reviewed_label'] ?? $reviewAiSuggestion['label'] ?? $report->ai_top_category['key'] ?? '',
        'severity_review_notes' => $textReview['review_notes'] ?? '',
        'severity_public_note' => $textReview['public_note'] ?? '',
    ];
@endphp

<div class="stack" data-severity-review data-severity-review-for="{{ $report->id }}" data-severity-review-mode="{{ $simplifiedReview ? 'simple' : 'full' }}" data-assessment-saved="{{ $textReview ? 'true' : 'false' }}">
    @if ($simplifiedReview)
        <details class="review-secondary-details" @if ($errors->hasAny(['ai_analysis', 'ai_suggestion'])) open @endif>
            <summary>AI details</summary>
            <div class="stack">
                <p>AI suggestions support review. Scores do not show certainty; the admin determines the final severity.</p>
    @else
        <strong>Confirm or correct severity</strong>
    @endif
    @if ($reviewAiSuggestion)
        <p><strong>{{ $currentAiSuggestion ? 'AI suggestion' : 'Original AI suggestion' }}:</strong> {{ ucwords(str_replace('_', ' ', $reviewAiSuggestion['label'])) }}
            @if ($reviewAiSuggestion['model_score'] !== null) · Model score {{ $reviewAiSuggestion['model_score'] }}% (uncalibrated)@endif
        </p>
        <p>{{ \App\Support\ReportAssessmentSummary::forReport($report) }}</p>
        @if ($report->ai_source === 'text_rule_advisory' || ($savedAiSuggestion['source'] ?? null) === 'text_rule_advisory')
            <p>Suggestion method: multilingual word/phrase rules. The rule has no confidence score; trained-model scores are shown separately when available.</p>
        @endif
    @elseif ($modelAbstained)
        @if ($report->ai_top_category)
            <p>Highest model category: <strong>{{ $report->ai_top_category['label'] }} ({{ number_format($report->ai_top_category['score'], 1) }}%)</strong>. Confirm or correct it after reviewing the description.</p>
        @else
            <p>AI analyzed this description but could not suggest a supported severity. Review the report or request more information.</p>
        @endif
    @else
        <p>AI suggestion unavailable for this report. An admin can record an assessment; reports created before activation can be analyzed with the active text model.</p>
    @endif
    @if (is_array($scoreBreakdown) && count($scoreBreakdown) === 4)
        <div data-ai-score-breakdown>
            <strong>{{ $textReview ? 'Original trained-model scores' : 'Trained-model scores' }} (uncalibrated)</strong>
            <table class="w-full text-left">
                <thead><tr><th scope="col">Category</th><th scope="col">Model score</th></tr></thead>
                <tbody>
                    @foreach (['minor' => 'Minor', 'serious' => 'Serious', 'critical' => 'Critical', 'needs_review' => 'Needs review'] as $scoreKey => $scoreLabel)
                        @if (isset($scoreBreakdown[$scoreKey]))
                            <tr><th scope="row">{{ $scoreLabel }}</th><td>{{ number_format((float) $scoreBreakdown[$scoreKey] * 100, 1) }}%</td></tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
            <p>These are classifier scores, not accuracy or certainty. A word/phrase suggestion can differ from the top model score. Admin review determines the final severity.</p>
        </div>
    @endif
    @if (! \App\Models\IncidentReport::manualOnlyMode() && config('services.ai_text.enabled')
        && ! in_array($report->ai_source, ['human_responder', 'text_human_override', 'manual_override'], true))
        <form method="POST" action="{{ route('reports.ai-suggestion', $report) }}" data-ai-analyze-form data-report-id="{{ $report->id }}">
            @csrf
            <button type="submit" class="btn btn-secondary">{{ $currentAiSuggestion || $modelAbstained ? 'Analyze description again' : 'Analyze description with AI' }}</button>
        </form>
        <p role="status" data-ai-analysis-feedback hidden></p>
    @endif
    @unless ($simplifiedReview)
        <p>Review the submitted description, then confirm or correct the severity below. Choose Needs review when the information is insufficient or unclear.</p>
    @endunless
    @if ($textReview)
        <p><strong>Reviewed by admin:</strong> {{ $textReview['reviewed_severity'] }} by {{ $textReview['actor_name'] }}
            on {{ \Illuminate\Support\Carbon::parse($textReview['occurred_at'])->timezone('Asia/Manila')->format('M d, Y h:i A') }}.
        </p>
        <p><strong>Decision:</strong> {{ match ($textReview['review_method'] ?? '') {
            'confirmed_ai' => 'Admin confirmed the AI suggestion.',
            'corrected_ai' => 'Admin corrected the AI suggestion.',
            default => 'Admin assessment recorded without an AI severity suggestion.',
        } }}</p>
    @endif
    @if ($simplifiedReview)
            </div>
        </details>
    @endif
    <form method="POST" action="{{ route('reports.severity-review', $report) }}" class="stack" data-assessment-form data-report-id="{{ $report->id }}" data-assessment-baseline="{{ json_encode($assessmentBaseline) }}">
        @csrf
        <input type="hidden" name="severity_review_report_id" value="{{ $report->id }}">
        <input type="hidden" name="training_description_sha256" value="{{ $currentTrainingDescriptionHash }}">
        <input type="hidden" name="training_incident_type" value="{{ $report->incident_type }}">
        <div class="field">
            <label>
                {{ $simplifiedReview ? 'Severity' : 'Reviewed severity' }}
                <select name="severity_review_label" required>
                    <option value="">{{ $simplifiedReview ? 'Choose severity' : 'Choose after reviewing the description' }}</option>
                    @foreach (['minor' => 'Minor', 'serious' => 'Serious', 'critical' => 'Critical', 'needs_review' => 'Needs review — insufficient or unclear information'] as $value => $label)
                        <option value="{{ $value }}" @selected($selectedReview === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <div class="field">
            <label>
                {{ $simplifiedReview ? 'Review note' : 'Reason for this text review' }}
                <textarea name="severity_review_notes" class="textarea" required maxlength="1000" rows="3" placeholder="Describe the supporting text or the information that is missing.">{{ $isSubmittedReview ? old('severity_review_notes') : ($textReview['review_notes'] ?? '') }}</textarea>
            </label>
            <p>{{ $simplifiedReview ? 'Internal note; not sent to the sender.' : 'This internal review note is separate from the response message sent to the civilian.' }}</p>
        </div>
        @if ($simplifiedReview)
            <details class="review-secondary-details" @if ($publicNoteOpen) open @endif>
                <summary>Sender explanation</summary>
                <div class="stack">
        @endif
        <div class="field">
            <label>
                Explanation for the civilian (optional)
                <textarea name="severity_public_note" class="textarea" maxlength="500" rows="2" placeholder="A short explanation suitable for the report's sender.">{{ $publicNote }}</textarea>
            </label>
            <p>Shown with the reviewed severity. Leave blank to use the standard assessment explanation. Do not include internal case notes.</p>
        </div>
        @if ($simplifiedReview)
                </div>
            </details>
            <details class="review-secondary-details" @if ($trainingOpen) open @endif>
                <summary>AI training</summary>
                <div class="stack">
        @endif
        <div class="field">
            @if ($trainingNeedsReview)
                <p role="status" data-training-review-required>Review the current report again before approving AI training.</p>
            @endif
            <label>
                <input type="checkbox" name="approve_ai_training" value="1" @checked($trainingInputMatches && old('approve_ai_training'))>
                Approve for AI training (optional)
            </label>
            <p>I am qualified to review this label, it is supported by the description alone, and I checked that the text contains no names, contact details, exact addresses, or other personal information. This is not a demo or test report. Approval prepares a learning example; it does not change the active model.</p>
            <p>Saving a later review without this approval removes the earlier example from the current training export.</p>
            <label>
                Description language (required only when approving training)
                <select name="training_language">
                    <option value="">Choose the language</option>
                    @foreach (['en' => 'English', 'tl' => 'Tagalog', 'ceb' => 'Bisaya / Cebuano', 'mixed' => 'Mixed language'] as $value => $label)
                        <option value="{{ $value }}" @selected($trainingInputMatches && old('training_language') === $value)>{{ $label }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        @if ($simplifiedReview)
                </div>
            </details>
        @endif
        @if ($isSubmittedReview)
            @error('severity_review_label')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('severity_review_notes')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('severity_public_note')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('approve_ai_training')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('training_language')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('training_description_sha256')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
            @error('training_incident_type')<p role="alert" data-assessment-error>{{ $message }}</p>@enderror
        @endif
        <p class="assessment-feedback" data-assessment-feedback data-assessment-state="{{ $assessmentState }}" role="status" aria-live="polite" @if ($assessmentState === '') hidden @endif>{{ $assessmentState === 'saved' ? 'Assessment saved.' : ($assessmentState === 'unsaved' ? 'Unsaved changes.' : '') }}</p>
        <div class="action-row assessment-actions">
            <button type="submit" class="btn btn-primary">{{ $simplifiedReview ? 'Save assessment' : ($reviewAiSuggestion ? 'Confirm severity' : 'Save admin assessment') }}</button>
            <button type="button" class="btn btn-secondary" data-assessment-cancel aria-label="Cancel assessment changes">Cancel</button>
        </div>
    </form>
</div>
<div class="divider"></div>
