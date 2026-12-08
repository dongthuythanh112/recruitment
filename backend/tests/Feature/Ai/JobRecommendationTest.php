<?php

namespace Tests\Feature\Ai;

use App\Models\Application;
use App\Models\CandidateProfile;
use App\Models\Company;
use App\Models\Industry;
use App\Models\Job;
use App\Models\JobRecommendation;
use App\Models\Resume;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class JobRecommendationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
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

    public function test_candidate_receives_ai_recommendations_persists_db_and_shows_applied_badge(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Sao Việt']);
        $industry = Industry::create(['name' => 'IT']);
        $php = Skill::create(['name' => 'PHP']);

        $appliedJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Lập trình viên Laravel Senior',
            'description' => 'Phát triển hệ thống Laravel',
            'location' => 'Hà Nội',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now()->subDay(),
        ]);
        $appliedJob->skills()->attach($php->id, ['is_required' => true, 'created_at' => now()]);

        $openJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Backend Engineer PHP',
            'description' => 'Xây dựng API hiệu năng cao',
            'location' => 'Hà Nội',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $expiredJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Tin hết hạn',
            'description' => 'Expired',
            'status' => Job::STATUS_APPROVED,
            'deadline' => today()->subDay(),
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Lập trình viên PHP Laravel',
            'address' => 'Hà Nội',
            'years_of_experience' => 3,
        ]);
        $candidate->skills()->attach($php->id, ['created_at' => now()]);

        $resume = Resume::create([
            'candidate_id' => $candidate->id,
            'title' => 'CV PHP',
            'file_path' => 'resumes/test.pdf',
            'original_filename' => 'test.pdf',
            'is_default' => true,
        ]);

        Application::create([
            'job_id' => $appliedJob->id,
            'candidate_id' => $candidate->id,
            'resume_id' => $resume->id,
            'status' => 'reviewing',
        ]);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.8, 0.1, 0.1, 0.1]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points/search' => function (Request $request) use ($appliedJob, $openJob, $expiredJob) {
                $body = $request->data();
                $this->assertSame('approved', $body['filter']['must'][0]['match']['value']);

                return Http::response([
                    'result' => [
                        ['id' => $appliedJob->id, 'score' => 0.91, 'payload' => []],
                        ['id' => $openJob->id, 'score' => 0.82, 'payload' => []],
                        ['id' => $expiredJob->id, 'score' => 0.99, 'payload' => []],
                    ],
                ], 200);
            },
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--jobs' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $appliedJob->id,
        ]);
        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $openJob->id,
        ]);

        $recordedBeforeGet = count(Http::recorded());

        $response = $this->actingAs($candUser)
            ->get(route('candidate.recommendations.index'))
            ->assertOk()
            ->assertSee('Lập trình viên Laravel Senior')
            ->assertSee('Backend Engineer PHP')
            ->assertSee('Đã ứng tuyển')
            ->assertDontSee('Hồ sơ và mô tả công việc có độ tương đồng ngữ nghĩa AI cao')
            ->assertDontSee('Tin hết hạn');

        $this->assertCount($recordedBeforeGet, Http::recorded());

        $recommended = $response->viewData('recommendedJobs');
        $this->assertCount(2, $recommended);
        $this->assertSame($appliedJob->id, $recommended[0]['job']->id);
        $this->assertTrue($recommended[0]['applied']);
        $this->assertFalse($recommended[1]['applied']);
    }

    public function test_falls_back_to_database_cache_when_ai_services_are_unreachable(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Fallback Co']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm Fallback AI',
            'description' => 'Mô tả',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Dev',
        ]);

        JobRecommendation::create([
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
            'match_score' => 87.50,
            'match_reason' => 'Khớp kỹ năng PHP',
            'status' => JobRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        $borderlineJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm Fallback 60%',
            'description' => 'Mô tả',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        JobRecommendation::create([
            'candidate_id' => $candidate->id,
            'job_id' => $borderlineJob->id,
            'match_score' => 60.00,
            'match_reason' => 'Vừa bằng ngưỡng',
            'status' => JobRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        config(['ai.enabled' => true]);
        Http::fake([
            '*' => Http::response([], 500),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--jobs' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
        ]);

        $recordedBeforeGet = count(Http::recorded());

        $response = $this->actingAs($candUser)
            ->get(route('candidate.recommendations.index'))
            ->assertOk()
            ->assertSee('Việc làm Fallback AI')
            ->assertSee('Phù hợp 88%');

        $this->assertCount($recordedBeforeGet, Http::recorded());

        $recommended = $response->viewData('recommendedJobs');
        $this->assertCount(1, $recommended);
        $this->assertSame($job->id, $recommended[0]['job']->id);
    }

    public function test_only_recommends_jobs_with_match_score_strictly_above_60(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Threshold Co']);
        $industry = Industry::create(['name' => 'IT']);

        $aboveJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm trên 60%',
            'description' => 'Phù hợp cao',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $equalJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm đúng 60%',
            'description' => 'Đúng ngưỡng 60%',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $belowJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm dưới 60%',
            'description' => 'Thấp hơn 60%',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Backend Developer',
        ]);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.8, 0.1, 0.1, 0.1]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points/search' => Http::response([
                'result' => [
                    ['id' => $aboveJob->id, 'score' => 0.75, 'payload' => []],
                    ['id' => $equalJob->id, 'score' => 0.60, 'payload' => []],
                    ['id' => $belowJob->id, 'score' => 0.50, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--jobs' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $aboveJob->id,
        ]);
        $this->assertDatabaseMissing('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $equalJob->id,
        ]);
        $this->assertDatabaseMissing('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $belowJob->id,
        ]);

        $recordedBeforeGet = count(Http::recorded());

        $response = $this->actingAs($candUser)
            ->get(route('candidate.recommendations.index'))
            ->assertOk();

        $this->assertCount($recordedBeforeGet, Http::recorded());

        $recommended = $response->viewData('recommendedJobs');
        $this->assertCount(1, $recommended);
        $this->assertSame($aboveJob->id, $recommended[0]['job']->id);
        $this->assertSame(75.0, $recommended[0]['score']);
    }

    public function test_home_and_recommendations_pages_make_zero_ai_http_calls(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Cache Read Co']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm từ DB',
            'description' => 'Mô tả',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Backend PHP',
        ]);

        JobRecommendation::create([
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
            'match_score' => 84.0,
            'match_reason' => 'Phù hợp ngữ nghĩa',
            'status' => JobRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        config(['ai.enabled' => true]);

        Http::fake();

        $this->actingAs($candUser)
            ->get(route('home'))
            ->assertOk()
            ->assertSee('Việc làm từ DB');

        $this->actingAs($candUser)
            ->get(route('candidate.recommendations.index'))
            ->assertOk()
            ->assertSee('Việc làm từ DB');

        Http::assertNothingSent();
    }

    public function test_refresh_command_prunes_stale_job_recommendations(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Prune Co']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm mới',
            'description' => 'Mô tả',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $staleJob = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Việc làm cũ',
            'description' => 'Mô tả',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Backend PHP',
        ]);

        JobRecommendation::create([
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
            'match_score' => 84.0,
            'match_reason' => 'Phù hợp ngữ nghĩa',
            'status' => JobRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        JobRecommendation::create([
            'candidate_id' => $candidate->id,
            'job_id' => $staleJob->id,
            'match_score' => 75.0,
            'match_reason' => 'Gợi ý cũ',
            'status' => JobRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.8, 0.1, 0.1, 0.1]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points/search' => Http::response([
                'result' => [
                    ['id' => $job->id, 'score' => 0.88, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--jobs' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $job->id,
        ]);
        $this->assertDatabaseMissing('job_recommendations', [
            'candidate_id' => $candidate->id,
            'job_id' => $staleJob->id,
        ]);
    }
}
