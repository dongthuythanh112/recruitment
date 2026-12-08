<?php

namespace Tests\Unit\Ai;

use App\Models\CandidateProfile;
use App\Models\Company;
use App\Models\Industry;
use App\Models\Job;
use App\Models\Skill;
use App\Models\User;
use App\Services\Ai\HybridMatchScorer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HybridMatchScorerTest extends TestCase
{
    use RefreshDatabase;

    public function test_computes_high_hybrid_score_when_all_criteria_match(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Tech Corp']);
        $industry = Industry::create(['name' => 'IT']);
        $php = Skill::create(['name' => 'PHP']);
        $laravel = Skill::create(['name' => 'Laravel']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Backend Developer',
            'description' => 'Build APIs',
            'location' => 'Hà Nội',
            'salary_min' => 15000000,
            'salary_max' => 25000000,
            'experience_years' => 2,
            'status' => Job::STATUS_APPROVED,
        ]);
        $job->skills()->sync([
            $php->id => ['is_required' => true, 'created_at' => now()],
            $laravel->id => ['is_required' => true, 'created_at' => now()],
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'Backend Developer',
            'address' => 'Cầu Giấy, Hà Nội',
            'years_of_experience' => 3,
            'desired_salary_min' => 18000000,
            'desired_salary_max' => 22000000,
        ]);
        $candidate->skills()->sync([
            $php->id => ['created_at' => now()],
            $laravel->id => ['created_at' => now()],
        ]);

        $result = app(HybridMatchScorer::class)->score($job, $candidate, 0.88);

        $this->assertGreaterThan(90.0, $result['match_score']);
        $this->assertLessThanOrEqual(100.0, $result['match_score']);
        $this->assertSame(['PHP', 'Laravel'], $result['details']['matched_skills']);
        $this->assertSame(100.0, $result['details']['experience_score']);
        $this->assertSame(100.0, $result['details']['salary_score']);
        $this->assertSame(100.0, $result['details']['location_score']);
        $this->assertNotEmpty($result['reasons']);
    }

    public function test_remote_job_grants_full_location_score_regardless_of_address(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Remote Corp']);
        $industry = Industry::create(['name' => 'Design']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'UI Designer',
            'description' => 'Remote design work',
            'workplace_type' => 'remote',
            'location' => 'Đà Nẵng',
            'status' => Job::STATUS_APPROVED,
        ]);

        $candUser = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $candUser->id,
            'desired_position' => 'UI Designer',
            'address' => 'Hà Nội',
        ]);

        $result = app(HybridMatchScorer::class)->score($job, $candidate, 0.80);

        $this->assertSame(100.0, $result['details']['location_score']);
        $this->assertContains('Hỗ trợ làm việc từ xa', $result['reasons']);
    }
}
