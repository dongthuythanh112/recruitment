<?php

namespace App\Observers;

use App\Models\Job;
use App\Services\Ai\VectorSyncService;
use Illuminate\Support\Facades\DB;

class JobObserver
{
    public function saved(Job $job): void
    {
        $jobId = (int) $job->id;

        DB::afterCommit(static function () use ($jobId): void {
            app(VectorSyncService::class)->dispatchJobSync($jobId);
        });
    }

    public function deleted(Job $job): void
    {
        $jobId = (int) $job->id;

        DB::afterCommit(static function () use ($jobId): void {
            app(VectorSyncService::class)->dispatchJobDelete($jobId);
        });
    }
}
