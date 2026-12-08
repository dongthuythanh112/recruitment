<?php

namespace Tests\Feature\Ai;

use App\Models\CandidateProfile;
use App\Models\CandidateRecommendation;
use App\Models\Company;
use App\Models\Industry;
use App\Models\Job;
use App\Models\Skill;
use App\Models\User;
use App\Services\CandidateSearchability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CandidateRecommendationTest extends TestCase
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
        ]);
    }

    public function test_recruiter_receives_ai_matched_candidates_for_job_and_persists_recommendations(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Tech Corp']);
        $industry = Industry::create(['name' => 'IT']);
        $laravel = Skill::create(['name' => 'Laravel']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Senior Laravel Engineer',
            'description' => 'Xây dựng hệ thống backend',
            'location' => 'Hà Nội',
            'experience_years' => 2,
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);
        $job->skills()->attach($laravel->id, ['is_required' => true, 'created_at' => now()]);

        $candUser1 = User::factory()->create(['name' => 'Ứng Viên Giỏi']);
        $cand1 = CandidateProfile::create([
            'user_id' => $candUser1->id,
            'desired_position' => 'Backend PHP Developer',
            'address' => 'Hà Nội',
            'years_of_experience' => 4,
        ]);
        $cand1->skills()->attach($laravel->id, ['created_at' => now()]);

        $candUser2 = User::factory()->create(['name' => 'Ứng Viên Ẩn']);
        $cand2 = CandidateProfile::create([
            'user_id' => $candUser2->id,
            'desired_position' => 'Backend PHP Developer',
        ]);

        app(CandidateSearchability::class)->setEnabled((int) $cand1->id, true);
        app(CandidateSearchability::class)->setEnabled((int) $cand2->id, false);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.5, 0.5, 0.5, 0.5]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points/search' => function (Request $request) use ($cand1, $cand2) {
                $must = $request->data()['filter']['must'] ?? [];
                $this->assertTrue(collect($must)->contains(fn ($c) => ($c['key'] ?? '') === 'is_searchable' && ($c['match']['value'] ?? null) === true));

                return Http::response([
                    'result' => [
                        ['id' => $cand1->id, 'score' => 0.90, 'payload' => []],
                        ['id' => $cand2->id, 'score' => 0.95, 'payload' => []],
                    ],
                ], 200);
            },
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--candidates' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $cand1->id,
        ]);
        $this->assertDatabaseMissing('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $cand2->id,
        ]);

        $recordedBeforeGet = count(Http::recorded());

        $this->actingAs($recruiter)
            ->get(route('recruiter.candidates.index', ['job_id' => $job->id]))
            ->assertOk()
            ->assertSee('Ứng Viên Giỏi')
            ->assertDontSee('Ứng Viên Ẩn')
            ->assertDontSee('Hồ sơ và mô tả công việc có độ tương đồng ngữ nghĩa AI cao')
            ->assertDontSee('Khớp kỹ năng: Laravel');

        $this->assertCount($recordedBeforeGet, Http::recorded());
    }

    public function test_recruiter_can_search_candidates_semantically_by_free_text_position(): void
    {
        $recruiter = User::factory()->recruiter()->create();

        $candUser = User::factory()->create(['name' => 'Nguyễn Văn Semantic']);
        $cand = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Kỹ sư dữ liệu Python',
            'address' => 'Hồ Chí Minh',
            'years_of_experience' => 3,
        ]);
        app(CandidateSearchability::class)->setEnabled((int) $cand->id, true);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.3, 0.7, 0.1, 0.2]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points/search' => Http::response([
                'result' => [
                    ['id' => $cand->id, 'score' => 0.86, 'payload' => []],
                ],
            ], 200),
        ]);

        $this->actingAs($recruiter)
            ->get(route('recruiter.candidates.index', ['position' => 'Data Engineer']))
            ->assertOk()
            ->assertSee('Nguyễn Văn Semantic')
            ->assertSee('Phù hợp 86%');
    }

    public function test_observer_auto_syncs_job_to_qdrant_when_ai_enabled(): void
    {
        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.1, 0.2, 0.3, 0.4]]], 200),
            'https://qdrant.dongdongshop.store/collections/*/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Auto Sync Co']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'DevOps Engineer',
            'description' => 'Kubernetes and CI/CD',
            'status' => Job::STATUS_APPROVED,
        ]);

        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/api/embed'));
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT'
            && str_contains($request->url(), '/collections/recruitment_jobs/points')
            && (($request->data()['points'][0]['id'] ?? null) === $job->id));
    }

    public function test_selecting_job_does_not_auto_filter_candidates_by_job_location(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Tech Corp']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Backend Developer',
            'description' => 'Xây dựng hệ thống backend',
            'location' => 'Hà Nội',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser = User::factory()->create(['name' => 'Ứng Viên Miền Nam']);
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Backend Developer',
            'address' => 'TP. Hồ Chí Minh',
        ]);
        app(CandidateSearchability::class)->setEnabled((int) $candidate->id, true);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.5, 0.5, 0.5, 0.5]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points/search' => Http::response([
                'result' => [
                    ['id' => $candidate->id, 'score' => 0.88, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--candidates' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $candidate->id,
        ]);

        $recordedBeforeGet = count(Http::recorded());

        $this->actingAs($recruiter)
            ->get(route('recruiter.candidates.index', ['job_id' => $job->id]))
            ->assertOk()
            ->assertSee('Ứng Viên Miền Nam');

        $this->assertCount($recordedBeforeGet, Http::recorded());
    }

    public function test_recruiter_candidate_index_makes_zero_ai_http_calls(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'DB Read Corp']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'PHP Engineer',
            'description' => 'Backend PHP',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser1 = User::factory()->create(['name' => 'Ứng Viên Hiện Tại']);
        $cand1 = CandidateProfile::create([
            'user_id' => $candUser1->id,
            'desired_position' => 'PHP Developer',
        ]);

        app(CandidateSearchability::class)->setEnabled((int) $cand1->id, true);

        CandidateRecommendation::create([
            'job_id' => $job->id,
            'candidate_id' => $cand1->id,
            'match_score' => 89.0,
            'match_reason' => 'Khớp kỹ năng PHP',
            'status' => CandidateRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        config(['ai.enabled' => true]);

        Http::fake();

        $this->actingAs($recruiter)
            ->get(route('recruiter.candidates.index'))
            ->assertOk()
            ->assertSee('Ứng Viên Hiện Tại');

        $this->actingAs($recruiter)
            ->get(route('recruiter.candidates.index', ['job_id' => $job->id]))
            ->assertOk()
            ->assertSee('Ứng Viên Hiện Tại');

        Http::assertNothingSent();
    }

    public function test_refresh_command_prunes_stale_candidate_recommendations(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Prune Candidate Corp']);
        $industry = Industry::create(['name' => 'IT']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'PHP Engineer',
            'description' => 'Backend PHP',
            'status' => Job::STATUS_APPROVED,
            'published_at' => now(),
        ]);

        $candUser1 = User::factory()->create(['name' => 'Ứng Viên Hiện Tại']);
        $cand1 = CandidateProfile::create([
            'user_id' => $candUser1->id,
            'desired_position' => 'PHP Developer',
        ]);

        $candUser2 = User::factory()->create(['name' => 'Ứng Viên Cũ']);
        $cand2 = CandidateProfile::create([
            'user_id' => $candUser2->id,
            'desired_position' => 'PHP Developer',
        ]);

        app(CandidateSearchability::class)->setEnabled((int) $cand1->id, true);
        app(CandidateSearchability::class)->setEnabled((int) $cand2->id, false);

        CandidateRecommendation::create([
            'job_id' => $job->id,
            'candidate_id' => $cand1->id,
            'match_score' => 89.0,
            'match_reason' => 'Khớp kỹ năng PHP',
            'status' => CandidateRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        CandidateRecommendation::create([
            'job_id' => $job->id,
            'candidate_id' => $cand2->id,
            'match_score' => 78.0,
            'match_reason' => 'Gợi ý cũ',
            'status' => CandidateRecommendation::STATUS_SUGGESTED,
            'recommended_at' => now(),
        ]);

        config(['ai.enabled' => true]);

        Http::fake([
            'http://localhost:11434/api/embed' => Http::response(['embeddings' => [[0.5, 0.5, 0.5, 0.5]]], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_jobs/points' => Http::response(['result' => []], 200),
            'https://qdrant.dongdongshop.store/collections/recruitment_candidates/points/search' => Http::response([
                'result' => [
                    ['id' => $cand1->id, 'score' => 0.90, 'payload' => []],
                ],
            ], 200),
            'https://qdrant.dongdongshop.store/collections/*' => Http::response(['status' => 'ok'], 200),
        ]);

        $this->artisan('ai:refresh-recommendations', ['--candidates' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $cand1->id,
        ]);
        $this->assertDatabaseMissing('candidate_recommendations', [
            'job_id' => $job->id,
            'candidate_id' => $cand2->id,
        ]);
    }
}
