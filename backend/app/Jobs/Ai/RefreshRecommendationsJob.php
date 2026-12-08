<?php

namespace App\Jobs\Ai;

use App\Services\CandidateRecommendationService;
use App\Services\JobRecommendationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class RefreshRecommendationsJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 180;

    public function __construct(
        public readonly bool $refreshJobs = true,
        public readonly bool $refreshCandidates = true,
    ) {
    }

    public function uniqueId(): string
    {
        return 'ai-refresh-recommendations:'
            .($this->refreshJobs ? '1' : '0')
            .':'.($this->refreshCandidates ? '1' : '0');
    }

    public function handle(
        JobRecommendationService $jobRecommendations,
        CandidateRecommendationService $candidateRecommendations,
    ): void {
        if (! config('ai.enabled')) {
            return;
        }

        if ($this->refreshJobs) {
            $jobStats = $jobRecommendations->refreshAll();
            Log::info('AI JobRecommendations refreshed', $jobStats);
        }

        if ($this->refreshCandidates) {
            $candidateStats = $candidateRecommendations->refreshAll();
            Log::info('AI CandidateRecommendations refreshed', $candidateStats);
        }
    }
}
