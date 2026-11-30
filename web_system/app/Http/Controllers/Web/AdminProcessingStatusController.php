<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\TextAnalysisWorkerHealth;
use Illuminate\Http\JsonResponse;

class AdminProcessingStatusController extends Controller
{
    public function __invoke(TextAnalysisWorkerHealth $health): JsonResponse
    {
        $status = $health->snapshot();

        return response()->json($status, in_array($status['status'], ['healthy', 'disabled'], true) ? 200 : 503, [
            'Cache-Control' => 'private, no-store, no-cache, max-age=0',
        ]);
    }
}
