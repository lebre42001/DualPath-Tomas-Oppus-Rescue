<?php

namespace App\Jobs;

use App\Models\IncidentReport;
use App\Services\AiTextSeverityClient;
use App\Support\IncidentFeedBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Advisory text analysis only; the emergency and its arrival alert already exist. */
class AnalyzeIncidentDescription implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 20;

    public ?string $descriptionHash = null;

    public ?string $categoryHash = null;

    public function __construct(
        public int $reportId,
        ?string $descriptionHash = null,
        ?string $categoryHash = null,
    ) {
        $this->descriptionHash = $descriptionHash;
        $this->categoryHash = $categoryHash;
        // Always durable, including when the web app's unrelated default queue is sync.
        // Insert on the report's transaction rather than an after-commit callback.
        $this->onConnection('database')->onQueue('ai-text')->beforeCommit();
    }

    public function backoff(): array
    {
        return [5, 20];
    }

    public function handle(AiTextSeverityClient $client): void
    {
        $report = IncidentReport::query()->find($this->reportId);
        if (! $this->awaitingAnalysis($report)) {
            return;
        }

        // Compatibility jobs without a snapshot bind before contacting the service.
        $this->descriptionHash ??= hash('sha256', (string) $report->description);
        $this->categoryHash ??= hash('sha256', (string) $report->incident_type);
        $description = (string) $report->description;
        $analysis = $client->analyzeForReport($description, null, $report->incident_type);

        if (($analysis['retryable'] ?? false) && $this->attempts() < $this->tries) {
            $this->release($this->backoff()[min($this->attempts() - 1, 1)]);

            return;
        }

        $this->apply($analysis);
    }

    public function failed(?Throwable $exception): void
    {
        // Do not leave a killed/exhausted job looking perpetually in progress.
        // Never copy remote exceptions, descriptions, or private paths into the report.
        $this->apply(app(AiTextSeverityClient::class)->needsReview());
    }

    protected function awaitingAnalysis(?IncidentReport $report): bool
    {
        return $report && in_array(strtolower((string) $report->transmission_type), ['online', 'lora'], true)
            && $report->ai_source === 'text_review' && $report->ai_status === 'pending'
            && ($this->descriptionHash === null || hash_equals($this->descriptionHash, hash('sha256', (string) $report->description)))
            && ($this->categoryHash === null || hash_equals($this->categoryHash, hash('sha256', (string) $report->incident_type)));
    }

    private function apply(array $analysis): void
    {
        $updated = DB::transaction(function () use ($analysis): ?IncidentReport {
            $report = IncidentReport::query()->lockForUpdate()->find($this->reportId);
            // A late/retried job must never replace a human decision, manual
            // re-analysis, edited/deleted input, or an already completed attempt.
            if (! $this->awaitingAnalysis($report)) {
                return null;
            }
            $report->update([
                'severity' => $analysis['severity'],
                'reported_fatality_flag' => $analysis['reported_fatality_flag'] ?? $report->reported_fatality_flag,
                'ai_summary' => $analysis['summary'],
                'ai_confidence' => $analysis['confidence'],
                'ai_source' => $analysis['source'],
                'ai_status' => $analysis['status'],
                'ai_model_name' => $analysis['model_name'],
                'ai_model_version' => $analysis['model_version'],
                'ai_review_required' => true,
                'ai_probabilities' => $analysis['probabilities'],
                'ai_processed_at' => $analysis['source'] === 'manual_only' ? null : now(),
                'ai_error_message' => null,
                'coordination_log' => [
                    ...($report->coordination_log ?? []),
                    [
                        'label' => 'Text AI suggestion requested',
                        'actor_name' => 'System', 'actor_role' => 'System',
                        'trigger' => strtolower((string) $report->transmission_type) === 'lora'
                            ? 'lora_description_received' : 'online_description_received',
                        'status' => $report->status,
                        'description_sha256' => hash('sha256', (string) $report->description),
                        'model_name' => $analysis['model_name'], 'model_version' => $analysis['model_version'],
                        'suggested_severity' => $analysis['severity'], 'occurred_at' => now()->toIso8601String(),
                    ],
                ],
            ]);

            return $report;
        });

        if ($updated) {
            IncidentFeedBroadcaster::dispatch($updated, 'ai_suggestion');
        }
    }
}
