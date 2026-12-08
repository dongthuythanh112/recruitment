<?php

namespace App\Observers;

use App\Services\Ai\VectorSyncService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CandidateRelationObserver
{
    public function saved(Model $model): void
    {
        $this->syncCandidate($model);
    }

    public function deleted(Model $model): void
    {
        $this->syncCandidate($model);
    }

    private function syncCandidate(Model $model): void
    {
        $candidateId = (int) $model->getAttribute('candidate_id');
        if ($candidateId <= 0) {
            return;
        }

        DB::afterCommit(static function () use ($candidateId): void {
            app(VectorSyncService::class)->dispatchCandidateSync($candidateId);
        });
    }
}
