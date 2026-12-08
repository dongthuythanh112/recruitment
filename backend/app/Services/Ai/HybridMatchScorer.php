<?php

namespace App\Services\Ai;

use App\Models\CandidateProfile;
use App\Models\Job;

class HybridMatchScorer
{
    public function __construct(private readonly EmbeddingTextBuilder $textBuilder)
    {
    }

    /**
     * @return array{
     *     match_score: float,
     *     reasons: array<int, string>,
     *     details: array<string, mixed>
     * }
     */
    public function score(Job $job, CandidateProfile $candidate, float $cosineScore): array
    {
        $job->loadMissing('skills');
        $candidate->loadMissing('skills');

        $semanticPct = max(0.0, min(1.0, $cosineScore)) * 100.0;
        $weightedSum = $semanticPct * 55.0;
        $activeWeight = 55.0;

        $reasons = [];
        if ($semanticPct >= 70.0) {
            $reasons[] = 'Hồ sơ và mô tả công việc có độ tương đồng ngữ nghĩa AI cao';
        } elseif ($semanticPct >= 50.0) {
            $reasons[] = 'Định hướng và kinh nghiệm phù hợp với vị trí';
        }

        $matchedSkillNames = [];
        $skillsPct = null;
        if ($job->skills->isNotEmpty()) {
            $candidateSkills = $candidate->skills
                ->map(fn ($skill) => $this->textBuilder->normalizeText($skill->name))
                ->filter()
                ->values()
                ->all();

            $totalSkillWeight = 0.0;
            $matchedSkillWeight = 0.0;

            foreach ($job->skills as $jobSkill) {
                $weight = (bool) ($jobSkill->pivot->is_required ?? true) ? 1.5 : 1.0;
                $totalSkillWeight += $weight;
                $normalized = $this->textBuilder->normalizeText($jobSkill->name);

                if ($normalized !== '' && in_array($normalized, $candidateSkills, true)) {
                    $matchedSkillWeight += $weight;
                    $matchedSkillNames[] = $jobSkill->name;
                }
            }

            $skillsPct = $totalSkillWeight > 0 ? ($matchedSkillWeight / $totalSkillWeight) * 100.0 : 0.0;
            $weightedSum += $skillsPct * 20.0;
            $activeWeight += 20.0;

            if ($matchedSkillNames !== []) {
                $reasons[] = 'Khớp kỹ năng: '.implode(', ', array_slice($matchedSkillNames, 0, 3));
            }
        }

        $experiencePct = null;
        if ($job->experience_years !== null && $candidate->years_of_experience !== null) {
            $required = (float) $job->experience_years;
            $actual = (float) $candidate->years_of_experience;

            if ($required <= 0 || $actual >= $required) {
                $experiencePct = 100.0;
                $reasons[] = 'Đạt kinh nghiệm yêu cầu';
            } else {
                $experiencePct = max(0.0, ($actual / $required) * 100.0);
            }

            $weightedSum += $experiencePct * 10.0;
            $activeWeight += 10.0;
        }

        $salaryPct = $this->salaryScore($job, $candidate);
        if ($salaryPct !== null) {
            $weightedSum += $salaryPct * 10.0;
            $activeWeight += 10.0;

            if ($salaryPct >= 80.0) {
                $reasons[] = 'Mức lương mong muốn phù hợp';
            }
        }

        $locationPct = $this->locationScore($job, $candidate);
        if ($locationPct !== null) {
            $weightedSum += $locationPct * 5.0;
            $activeWeight += 5.0;

            if ($locationPct >= 100.0) {
                $reasons[] = $job->workplace_type === 'remote' ? 'Hỗ trợ làm việc từ xa' : 'Địa điểm phù hợp';
            }
        }

        $finalScore = round(max(0.0, min(100.0, $weightedSum / $activeWeight)), 2);

        if ($reasons === []) {
            $reasons[] = 'Phù hợp về ngữ nghĩa nội dung theo phân tích AI';
        }

        return [
            'match_score' => $finalScore,
            'reasons' => array_values(array_unique($reasons)),
            'details' => [
                'semantic_similarity' => round($cosineScore, 4),
                'semantic_score' => round($semanticPct, 2),
                'skills_score' => $skillsPct !== null ? round($skillsPct, 2) : null,
                'matched_skills' => $matchedSkillNames,
                'experience_score' => $experiencePct !== null ? round($experiencePct, 2) : null,
                'salary_score' => $salaryPct !== null ? round($salaryPct, 2) : null,
                'location_score' => $locationPct !== null ? round($locationPct, 2) : null,
            ],
        ];
    }

    private function salaryScore(Job $job, CandidateProfile $candidate): ?float
    {
        $jobHasSalary = $job->salary_min !== null || $job->salary_max !== null;
        $candidateHasSalary = $candidate->desired_salary_min !== null || $candidate->desired_salary_max !== null;

        if (! $jobHasSalary || ! $candidateHasSalary) {
            return null;
        }

        if (($job->salary_currency ?? 'VND') !== 'VND') {
            return null;
        }

        $jobMin = $job->salary_min !== null ? (float) $job->salary_min : 0.0;
        $jobMax = $job->salary_max !== null ? (float) $job->salary_max : INF;
        $candMin = $candidate->desired_salary_min !== null ? (float) $candidate->desired_salary_min : 0.0;
        $candMax = $candidate->desired_salary_max !== null ? (float) $candidate->desired_salary_max : INF;

        if ($candMin <= $jobMax && $jobMin <= $candMax) {
            return 100.0;
        }

        $gap = $candMin > $jobMax ? ($candMin - $jobMax) : ($jobMin - $candMax);
        $reference = max(1.0, is_finite($jobMax) ? $jobMax : $jobMin, is_finite($candMax) ? $candMax : $candMin);

        return max(0.0, 100.0 - (($gap / $reference) * 150.0));
    }

    private function locationScore(Job $job, CandidateProfile $candidate): ?float
    {
        if ($job->workplace_type === 'remote') {
            return 100.0;
        }

        $jobLoc = $this->textBuilder->normalizeLocation($job->location);
        $candLoc = $this->textBuilder->normalizeLocation($candidate->address);

        if ($jobLoc === '' || $candLoc === '') {
            return null;
        }

        if ($jobLoc === $candLoc || str_contains($candLoc, $jobLoc) || str_contains($jobLoc, $candLoc)) {
            return 100.0;
        }

        return 0.0;
    }
}
