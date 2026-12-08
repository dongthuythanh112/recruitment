<?php

namespace App\Observers;

use App\Models\User;
use App\Services\Ai\VectorSyncService;
use Illuminate\Support\Facades\DB;

class UserObserver
{
    public function updated(User $user): void
    {
        if (! $user->wasChanged('status')) {
            return;
        }

        $candidateId = $user->candidateProfile()->value('id');
        if (! $candidateId) {
            return;
        }

        $candidateId = (int) $candidateId;
        DB::afterCommit(static function () use ($candidateId): void {
            app(VectorSyncService::class)->dispatchCandidatePayloadSync($candidateId);
        });
    }
}
