<?php

namespace Tests\Feature\Ai;

use App\Jobs\Ai\RefreshRecommendationsJob;
use App\Models\CandidateProfile;
use App\Models\Company;
use App\Models\Industry;
use App\Models\Job;
use App\Models\User;
use App\Services\CandidateSearchability;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RefreshRecommendationsScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'ai.enabled' => false,
            'ai.sync_mode' => 'sync',
            'ai.ollama.base_url' => 'http://localhost:11434',
            'ai.ollama.vector_size' => 4,
            'ai.qdrant.url' => 'https://qdrant.dongdongshop.store',
            'ai.qdrant.collection_prefix' => 'recruitment_',
            'ai.min_similarity' => 0.45,
            'ai.min_job_match_score' => 60.0,
        ]);
    }

    public function test_schedule_registers_refresh_recommendations_every_three_minutes(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());

        $event = $events->first(fn ($e) => str_contains((string) $e->command, 'ai:refresh-recommendations'));

        $this->assertNotNull($event);
        $this->assertSame('*/3 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_command_with_queue_option_dispatches_job(): void
    {
        Queue::fake();
        config(['ai.enabled' => true]);

        $this->artisan('ai:refresh-recommendations', ['--queue' => true])
            ->assertSuccessful();

        Queue::assertPushed(RefreshRecommendationsJob::class, fn (RefreshRecommendationsJob $job) => $job->refreshJobs && $job->refreshCandidates);
    }

    public function test_command_skips_cleanly_when_ai_is_disabled(): void
    {
        Http::fake();
        config(['ai.enabled' => false]);

        $this->artisan('ai:refresh-recommendations')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_refresh_job_executes_both_job_and_candidate_refreshes(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Job Sync Co']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Laravel Engineer',
            'description' => 'Backend Laravel',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create(['name' => 'Ứng Viên Job Sync']);
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Laravel Developer',
        ]);
        app(CandidateSearchability::class)->setEnabled((int) $candidate->id, true);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.7, 0.2, 0.1, 0.1]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points/search' => Http::response([
                'result' => [
                    ['id' => $job->id, 'score' => 0.85, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points/search' => Http::response([
                'result' => [
                    ['id' => $candidate->id, 'score' => 0.85, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        RefreshRecommendationsJob::dispatchSync();

        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
        ]);
        $this->assertDatabaseHas('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $candidate->id,
        ]);
    }
}
