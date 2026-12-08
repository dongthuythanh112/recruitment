<?php

namespace App\Jobs\Ai;

use App\Services\Ai\VectorSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncJobEmbedding implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 10;

    public function __construct(public readonly int $jobId)
    {
    }

    public function handle(VectorSyncService $sync): void
    {
        $sync->syncJobNow($this->jobId);
    }
}
