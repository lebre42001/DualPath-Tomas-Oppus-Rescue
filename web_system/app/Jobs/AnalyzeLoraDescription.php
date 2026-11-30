<?php

namespace App\Jobs;

use App\Models\IncidentReport;

/** Compatibility for previously dispatched LoRa-only description jobs. */
class AnalyzeLoraDescription extends AnalyzeIncidentDescription
{
    protected function awaitingAnalysis(?IncidentReport $report): bool
    {
        return $report?->transmission_type === 'lora' && parent::awaitingAnalysis($report);
    }
}
