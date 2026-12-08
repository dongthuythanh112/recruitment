<?php

namespace App\Observers;

use App\Models\CandidateProfile;
use App\Services\Ai\VectorSyncService;
use Illuminate\Support\Facades\DB;

class CandidateProfileObserver
{
    public function saved(CandidateProfile $profile): void
    {
        $candidateId = (int) $profile->id;

        DB::afterCommit(static function () use ($candidateId): void {
            app(VectorSyncService::class)->dispatchCandidateSync($candidateId);
        });
    }

    public function deleted(CandidateProfile $profile): void
    {
        $candidateId = (int) $profile->id;

        DB::afterCommit(static function () use ($candidateId): void {
            app(VectorSyncService::class)->dispatchCandidateDelete($candidateId);
        });
    }
}
