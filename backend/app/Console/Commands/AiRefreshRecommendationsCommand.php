<?php

namespace App\Console\Commands;

use App\Jobs\Ai\RefreshRecommendationsJob;
use App\Services\CandidateRecommendationService;
use App\Services\JobRecommendationService;
use Illuminate\Console\Command;

class AiRefreshRecommendationsCommand extends Command
{
    protected $signature = 'ai:refresh-recommendations
        {--jobs : Chỉ cập nhật danh sách gợi ý việc làm cho ứng viên}
        {--candidates : Chỉ cập nhật danh sách gợi ý ứng viên cho tin tuyển dụng}
        {--queue : Đẩy job vào hàng đợi Laravel thay vì chạy trực tiếp}';

    protected $description = 'Làm mới danh sách gợi ý việc làm và gợi ý ứng viên bằng AI và lưu vào cơ sở dữ liệu';

    public function handle(
        JobRecommendationService $jobRecommendations,
        CandidateRecommendationService $candidateRecommendations,
    ): int {
        if (! config('ai.enabled')) {
            $this->warn('AI_ENABLED đang tắt; bỏ qua làm mới gợi ý.');

            return self::SUCCESS;
        }

        $onlyJobs = (bool) $this->option('jobs');
        $onlyCandidates = (bool) $this->option('candidates');
        $runJobs = $onlyJobs || ! $onlyCandidates;
        $runCandidates = $onlyCandidates || ! $onlyJobs;

        if ((bool) $this->option('queue')) {
            RefreshRecommendationsJob::dispatch($runJobs, $runCandidates);
            $this->info('Đã đẩy job làm mới gợi ý vào hàng đợi.');

            return self::SUCCESS;
        }

        if ($runJobs) {
            $stats = $jobRecommendations->refreshAll();
            $this->info("Gợi ý việc làm: xử lý {$stats['processed']}, cập nhật {$stats['updated']}, bỏ qua {$stats['skipped']}, lỗi {$stats['failed']}.");
        }

        if ($runCandidates) {
            $stats = $candidateRecommendations->refreshAll();
            $this->info("Gợi ý ứng viên: xử lý {$stats['processed']}, cập nhật {$stats['updated']}, bỏ qua {$stats['skipped']}, lỗi {$stats['failed']}.");
        }

        return self::SUCCESS;
    }
}
