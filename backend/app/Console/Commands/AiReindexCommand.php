<?php

namespace App\Console\Commands;

use App\Models\CandidateProfile;
use App\Models\Job;
use App\Services\Ai\QdrantService;
use App\Services\Ai\VectorSyncService;
use Illuminate\Console\Command;

class AiReindexCommand extends Command
{
    protected $signature = 'ai:reindex
        {--jobs : Chỉ đồng bộ lại tin tuyển dụng}
        {--candidates : Chỉ đồng bộ lại hồ sơ ứng viên}
        {--fresh : Xóa collection cũ, tạo lại và ép embed toàn bộ}';

    protected $description = 'Đồng bộ toàn bộ dữ liệu tin tuyển dụng và hồ sơ ứng viên lên Qdrant';

    public function handle(QdrantService $qdrant, VectorSyncService $sync): int
    {
        $onlyJobs = (bool) $this->option('jobs');
        $onlyCandidates = (bool) $this->option('candidates');
        $syncJobs = $onlyJobs || ! $onlyCandidates;
        $syncCandidates = $onlyCandidates || ! $onlyJobs;
        $fresh = (bool) $this->option('fresh');

        if ($fresh) {
            if ($syncJobs) {
                $qdrant->deleteCollection($qdrant->jobsCollection());
            }
            if ($syncCandidates) {
                $qdrant->deleteCollection($qdrant->candidatesCollection());
            }
        }

        $qdrant->ensureAllCollections();

        if ($syncJobs) {
            $jobs = Job::with(['company', 'industry.parent', 'skills'])->get();
            $count = $sync->batchSyncJobs($jobs, $fresh);
            $this->info("Đã đồng bộ {$count}/{$jobs->count()} tin tuyển dụng lên {$qdrant->jobsCollection()}.");
        }

        if ($syncCandidates) {
            $candidates = CandidateProfile::with([
                'user',
                'skills',
                'experiences' => fn ($query) => $query->orderByDesc('start_date'),
                'educations' => fn ($query) => $query->orderByDesc('start_date'),
            ])->get();
            $count = $sync->batchSyncCandidates($candidates, $fresh);
            $this->info("Đã đồng bộ {$count}/{$candidates->count()} hồ sơ ứng viên lên {$qdrant->candidatesCollection()}.");
        }

        return self::SUCCESS;
    }
}
