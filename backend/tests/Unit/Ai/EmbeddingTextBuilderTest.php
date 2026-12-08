<?php

namespace Tests\Unit\Ai;

use App\Models\CandidateProfile;
use App\Models\Company;
use App\Models\Industry;
use App\Models\Job;
use App\Models\Skill;
use App\Models\User;
use App\Services\Ai\EmbeddingTextBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EmbeddingTextBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_builds_structured_job_text_and_payload(): void
    {
        $recruiter = User::factory()->recruiter()->create();
        $company = Company::create(['name' => 'Công ty Sao Việt']);
        $parent = Industry::create(['name' => 'Công nghệ thông tin']);
        $industry = Industry::create(['name' => 'Phát triển phần mềm', 'parent_id' => $parent->id]);
        $php = Skill::create(['name' => 'PHP']);
        $laravel = Skill::create(['name' => 'Laravel']);

        $job = Job::create([
            'company_id' => $company->id,
            'created_by' => $recruiter->id,
            'industry_id' => $industry->id,
            'title' => 'Lập trình viên Backend Laravel',
            'description' => '<p>Xây dựng API và tối ưu database.</p>',
            'requirements' => 'Có kinh nghiệm PHP 8 và MySQL.',
            'employment_type' => 'full_time',
            'workplace_type' => 'hybrid',
            'location' => 'TP. Hồ Chí Minh',
            'salary_min' => 20000000,
            'salary_max' => 30000000,
            'experience_years' => 2,
            'status' => Job::STATUS_APPROVED,
        ]);
        $job->skills()->sync([
            $php->id => ['is_required' => true, 'created_at' => now()],
            $laravel->id => ['is_required' => false, 'created_at' => now()],
        ]);

        $built = app(EmbeddingTextBuilder::class)->forJob($job);

        $this->assertStringContainsString('Lập trình viên Backend Laravel', $built['text']);
        $this->assertStringContainsString('Công nghệ thông tin - Phát triển phần mềm', $built['text']);
        $this->assertStringContainsString('Kỹ năng bắt buộc: PHP', $built['text']);
        $this->assertStringContainsString('Kỹ năng ưu tiên: Laravel', $built['text']);
        $this->assertStringNotContainsString('Địa điểm:', $built['text']);
        $this->assertSame('ho chi minh', $built['payload']['location_normalized']);
        $this->assertSame('approved', $built['payload']['status']);
        $this->assertSame(['php', 'laravel'], $built['payload']['skills']);
        $this->assertSame(64, strlen($built['hash']));
    }

    public function test_builds_candidate_text_only_from_profile_data_and_ignores_uploaded_resumes(): void
    {
        $user = User::factory()->create();
        $candidate = CandidateProfile::create([
            'user_id' => $user->id,
            'desired_position' => 'Kỹ sư Backend',
            'summary' => 'Chuyên xây dựng API hiệu năng cao.',
            'address' => 'TP.HCM',
            'years_of_experience' => 3,
        ]);
        $skill = Skill::create(['name' => 'Laravel']);
        $candidate->skills()->attach($skill->id, ['level' => 'Tốt', 'created_at' => now()]);
        $candidate->experiences()->create([
            'company_name' => 'Công ty ABC',
            'position' => 'Backend Developer',
            'description' => 'Phát triển microservices.',
        ]);
        $candidate->educations()->create([
            'school_name' => 'Đại học Bách Khoa',
            'degree' => 'Kỹ sư',
            'major' => 'Công nghệ thông tin',
        ]);
        $candidate->resumes()->create([
            'title' => 'CV Đặc Biệt Không Dùng Để Embed',
            'file_path' => 'resumes/cv.pdf',
            'original_filename' => 'cv.pdf',
            'is_default' => true,
        ]);

        $built = app(EmbeddingTextBuilder::class)->forCandidate($candidate, true);

        $this->assertTrue($built['has_content']);
        $this->assertStringContainsString('Kỹ sư Backend', $built['text']);
        $this->assertStringContainsString('Chuyên xây dựng API hiệu năng cao.', $built['text']);
        $this->assertStringContainsString('Laravel (Tốt)', $built['text']);
        $this->assertStringContainsString('Backend Developer - tại Công ty ABC', $built['text']);
        $this->assertStringContainsString('Kỹ sư - Công nghệ thông tin - tại Đại học Bách Khoa', $built['text']);
        $this->assertStringNotContainsString('CV Đặc Biệt Không Dùng Để Embed', $built['text']);
        $this->assertStringNotContainsString('Địa điểm sinh sống:', $built['text']);
        $this->assertSame('ho chi minh', $built['payload']['location_normalized']);
        $this->assertTrue($built['payload']['is_searchable']);
    }

    public function test_marks_empty_candidate_profile_as_without_content_even_with_resume(): void
    {
        $user = User::factory()->create();
        $candidate = CandidateProfile::create(['user_id' => $user->id]);
        $candidate->resumes()->create([
            'title' => 'CV Upload Only',
            'file_path' => 'resumes/cv.pdf',
            'original_filename' => 'cv.pdf',
            'is_default' => true,
        ]);

        $built = app(EmbeddingTextBuilder::class)->forCandidate($candidate, false);

        $this->assertFalse($built['has_content']);
    }
}
