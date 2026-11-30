<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

trait RunsTextAnalysisQueue
{
    /** Exercise the real database worker, including the two bounded retry delays. */
    protected function runTextAnalysisQueue(): void
    {
        for ($round = 0; $round < 3; $round++) {
            $this->artisan('queue:work', [
                'connection' => 'database', '--queue' => 'ai-text', '--stop-when-empty' => true,
                '--sleep' => 0, '--tries' => 3, '--timeout' => 20, '--memory' => 512,
            ])->assertExitCode(0);
            if (! DB::table('jobs')->where('queue', 'ai-text')->exists()) {
                return;
            }
            $this->travel(21)->seconds();
        }
        $this->assertDatabaseCount('jobs', 0);
    }
}
