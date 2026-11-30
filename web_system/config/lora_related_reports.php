<?php

return [
    // Retrieval heuristic only: compare server arrivals within this many hours
    // before and after the selected report. Delayed LoRa delivery means this is
    // not an estimate of when the incident happened.
    'window_hours' => (int) env('LORA_RELATED_REPORTS_WINDOW_HOURS', 24),

    // The query takes a bounded sample on both sides of the selected receipt.
    'candidate_limit_per_side' => (int) env('LORA_RELATED_REPORTS_CANDIDATE_LIMIT_PER_SIDE', 50),
    'result_limit' => (int) env('LORA_RELATED_REPORTS_RESULT_LIMIT', 5),
];
