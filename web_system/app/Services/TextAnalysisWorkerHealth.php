<?php

namespace App\Services;

use App\Models\IncidentReport;
use Carbon\CarbonImmutable;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class TextAnalysisWorkerHealth
{
    private const HEARTBEAT_KEY = 'ops:ai-text-worker:last-seen';

    private const HEARTBEAT_TTL = 90;

    private ?int $lastWriteAt = null;

    /** Called only by the real database worker's loop, never by status requests. */
    public function heartbeat(Looping $event): void
    {
        if ($event->connectionName !== 'database'
            || ! in_array('ai-text', array_map('trim', explode(',', (string) $event->queue)), true)) {
            return;
        }
        $now = now()->timestamp;
        if ($this->lastWriteAt !== null && $now >= $this->lastWriteAt && $now - $this->lastWriteAt < 15) {
            return;
        }
        $this->lastWriteAt = $now;
        try {
            // CACHE_STORE=file is container-local; this explicit store is shared.
            Cache::store('database')->put(self::HEARTBEAT_KEY, $now, self::HEARTBEAT_TTL);
        } catch (Throwable) {
            // Monitoring failures must not stop emergency analysis or log secrets.
        }
    }

    public function snapshot(): array
    {
        $disabled = IncidentReport::manualOnlyMode() || ! config('services.ai_text.enabled', false);
        try {
            $lastSeen = Cache::store('database')->get(self::HEARTBEAT_KEY);
            $age = is_int($lastSeen) ? max(0, now()->timestamp - $lastSeen) : null;
            $healthy = $age !== null && $age < self::HEARTBEAT_TTL;
            $queue = DB::connection(config('queue.connections.database.connection'));
            $oldest = IncidentReport::query()->where('ai_source', 'text_review')
                ->where('ai_status', 'pending')->min('created_at');

            return [
                'status' => $disabled ? 'disabled' : ($healthy ? 'healthy' : 'worker_unavailable'),
                'worker_last_seen_at' => is_int($lastSeen) ? CarbonImmutable::createFromTimestampUTC($lastSeen)->toIso8601String() : null,
                'worker_last_seen_seconds_ago' => $age,
                'queued' => $queue->table(config('queue.connections.database.table', 'jobs'))->where('queue', 'ai-text')->count(),
                'failed' => DB::connection(config('queue.failed.database'))
                    ->table(config('queue.failed.table', 'failed_jobs'))->where('connection', 'database')->where('queue', 'ai-text')->count(),
                'oldest_pending_age_seconds' => $oldest === null ? null
                    : max(0, (int) CarbonImmutable::parse($oldest)->diffInSeconds(now())),
            ];
        } catch (Throwable) {
            return [
                'status' => 'unavailable', 'worker_last_seen_at' => null, 'worker_last_seen_seconds_ago' => null,
                'queued' => null, 'failed' => null, 'oldest_pending_age_seconds' => null,
            ];
        }
    }
}
