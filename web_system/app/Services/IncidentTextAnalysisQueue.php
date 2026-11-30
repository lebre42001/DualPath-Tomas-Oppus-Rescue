<?php

namespace App\Services;

use App\Jobs\AnalyzeIncidentDescription;
use App\Models\IncidentReport;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class IncidentTextAnalysisQueue
{
    /** Called within the same database transaction that receives a new report. */
    public function enqueue(IncidentReport $report): void
    {
        if ($report->ai_source !== 'text_review' || $report->ai_status !== 'pending') {
            return;
        }

        try {
            // A savepoint isolates a broken queue table/driver from emergency receipt.
            DB::transaction(fn () => Bus::dispatch(new AnalyzeIncidentDescription(
                $report->id,
                hash('sha256', (string) $report->description),
                hash('sha256', (string) $report->incident_type),
            )));
        } catch (Throwable) {
            $report->update([
                'ai_status' => 'needs_review',
                'ai_summary' => 'The report was received. Automated description analysis is unavailable; admin review is required.',
            ]);
            Log::warning('Advisory analysis could not be queued; report retained for admin review.', ['report_id' => $report->id]);
        }
    }
}
