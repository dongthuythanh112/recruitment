<?php

namespace App\Services\Ai;

use App\Models\CandidateProfile;
use App\Models\Job;
use Illuminate\Support\Str;

class EmbeddingTextBuilder
{

    /**
     * @return array{text: string, hash: string, payload: array<string, mixed>}
     */
    public function forJob(Job $job): array
    {
        $job->loadMissing(['company', 'industry.parent', 'skills']);

        $industryParts = array_filter([
            $job->industry?->parent?->name,
            $job->industry?->name,
        ]);

        $requiredSkills = $job->skills
            ->filter(fn ($skill) => (bool) ($skill->pivot->is_required ?? true))
            ->pluck('name')
            ->all();
        $optionalSkills = $job->skills
            ->reject(fn ($skill) => (bool) ($skill->pivot->is_required ?? true))
            ->pluck('name')
            ->all();

        $employmentLabel = Job::EMPLOYMENT_TYPE_LABELS[$job->employment_type] ?? $job->employment_type;
        $workplaceLabel = Job::WORKPLACE_TYPE_LABELS[$job->workplace_type] ?? $job->workplace_type;

        $lines = array_filter([
            'Vị trí tuyển dụng: '.$job->title,
            $industryParts !== [] ? 'Ngành nghề: '.implode(' - ', $industryParts) : null,
            $job->company?->name ? 'Công ty: '.$job->company->name : null,
            $requiredSkills !== [] ? 'Kỹ năng bắt buộc: '.implode(', ', $requiredSkills) : null,
            $optionalSkills !== [] ? 'Kỹ năng ưu tiên: '.implode(', ', $optionalSkills) : null,
            $job->experience_years !== null ? 'Kinh nghiệm yêu cầu: '.$job->experience_years.' năm' : null,
            $workplaceLabel ? 'Hình thức làm việc: '.$workplaceLabel : null,
            $employmentLabel ? 'Loại hợp đồng: '.$employmentLabel : null,
            $job->location ? 'Địa điểm: '.$job->location : null,
            $job->description ? 'Mô tả công việc: '.$this->cleanText($job->description, 2500) : null,
            $job->requirements ? 'Yêu cầu ứng viên: '.$this->cleanText($job->requirements, 2000) : null,
            $job->benefits ? 'Quyền lợi: '.$this->cleanText($job->benefits, 800) : null,
        ]);

        $text = implode("\n", $lines);
        $hash = hash('sha256', $text);

        return [
            'text' => $text,
            'hash' => $hash,
            'payload' => [
                'job_id' => (int) $job->id,
                'company_id' => (int) $job->company_id,
                'created_by' => (int) $job->created_by,
                'industry_id' => (int) $job->industry_id,
                'status' => (string) $job->status,
                'deadline_ts' => $job->deadline ? $job->deadline->copy()->endOfDay()->timestamp : null,
                'location_normalized' => $this->normalizeLocation($job->location),
                'workplace_type' => $job->workplace_type,
                'salary_min' => $job->salary_min !== null ? (float) $job->salary_min : null,
                'salary_max' => $job->salary_max !== null ? (float) $job->salary_max : null,
                'salary_currency' => $job->salary_currency ?? 'VND',
                'experience_years' => $job->experience_years !== null ? (float) $job->experience_years : null,
                'skills' => $job->skills->pluck('name')->map(fn (string $name) => $this->normalizeText($name))->values()->all(),
                'content_hash' => $hash,
            ],
        ];
    }

    /**
     * @return array{text: string, hash: string, has_content: bool, payload: array<string, mixed>}
     */
    public function forCandidate(CandidateProfile $candidate, bool $isSearchable): array
    {
        $candidate->loadMissing([
            'user',
            'skills',
            'experiences' => fn ($query) => $query->orderByDesc('start_date'),
            'educations' => fn ($query) => $query->orderByDesc('start_date'),
        ]);

        $skillsText = $candidate->skills->map(function ($skill): string {
            $level = $skill->pivot->level ?? null;

            return $level ? "{$skill->name} ({$level})" : $skill->name;
        })->implode(', ');

        $experiencesText = $candidate->experiences->map(function ($exp): string {
            $parts = array_filter([
                $exp->position,
                $exp->company_name ? 'tại '.$exp->company_name : null,
                $exp->description ? $this->cleanText($exp->description, 600) : null,
            ]);

            return implode(' - ', $parts);
        })->filter()->implode('; ');

        $educationsText = $candidate->educations->map(function ($edu): string {
            $parts = array_filter([
                $edu->degree,
                $edu->major,
                $edu->school_name ? 'tại '.$edu->school_name : null,
                $edu->description ? $this->cleanText($edu->description, 300) : null,
            ]);

            return implode(' - ', $parts);
        })->filter()->implode('; ');

        $meaningfulParts = array_filter([
            $candidate->desired_position ? 'Vị trí mong muốn: '.$candidate->desired_position : null,
            $candidate->summary ? 'Giới thiệu bản thân: '.$this->cleanText($candidate->summary, 1500) : null,
            $skillsText !== '' ? 'Kỹ năng: '.$skillsText : null,
            $experiencesText !== '' ? 'Kinh nghiệm làm việc: '.$experiencesText : null,
            $educationsText !== '' ? 'Học vấn: '.$educationsText : null,
        ]);

        $hasContent = $meaningfulParts !== [];

        $lines = array_values(array_filter([
            ...$meaningfulParts,
            $candidate->years_of_experience !== null ? 'Số năm kinh nghiệm: '.$candidate->years_of_experience.' năm' : null,
            $candidate->address ? 'Địa điểm sinh sống: '.$candidate->address : null,
        ]));

        $text = implode("\n", $lines);
        $hash = hash('sha256', $text);

        return [
            'text' => $text,
            'hash' => $hash,
            'has_content' => $hasContent,
            'payload' => [
                'candidate_id' => (int) $candidate->id,
                'user_id' => (int) $candidate->user_id,
                'user_status' => (string) ($candidate->user?->status ?? 'active'),
                'is_searchable' => $isSearchable,
                'location_normalized' => $this->normalizeLocation($candidate->address),
                'years_of_experience' => $candidate->years_of_experience !== null ? (float) $candidate->years_of_experience : null,
                'desired_salary_min' => $candidate->desired_salary_min !== null ? (float) $candidate->desired_salary_min : null,
                'desired_salary_max' => $candidate->desired_salary_max !== null ? (float) $candidate->desired_salary_max : null,
                'skills' => $candidate->skills->pluck('name')->map(fn (string $name) => $this->normalizeText($name))->values()->all(),
                'has_content' => $hasContent,
                'content_hash' => $hash,
            ],
        ];
    }

    public function normalizeLocation(?string $location): string
    {
        $normalized = $this->normalizeText($location);
        if ($normalized === '') {
            return '';
        }

        $aliases = [
            'ho chi minh' => ['tp. hcm', 'tp.hcm', 'tp hcm', 'tphcm', 'hcm', 'ho chi minh', 'sai gon'],
            'ha noi' => ['ha noi', 'tp ha noi', 'tp. ha noi', 'hn'],
            'da nang' => ['da nang', 'tp da nang', 'tp. da nang'],
            'hai phong' => ['hai phong', 'tp hai phong'],
            'can tho' => ['can tho', 'tp can tho'],
            'binh duong' => ['binh duong'],
            'dong nai' => ['dong nai'],
        ];

        foreach ($aliases as $canonical => $variants) {
            foreach ($variants as $variant) {
                if ($normalized === $variant || str_contains($normalized, $variant)) {
                    return $canonical;
                }
            }
        }

        return $normalized;
    }

    public function normalizeText(?string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', Str::ascii(mb_strtolower($value ?? ''))));
    }

    private function cleanText(?string $value, int $limit): string
    {
        $stripped = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $value)));

        return Str::limit($stripped, $limit, '');
    }
}
