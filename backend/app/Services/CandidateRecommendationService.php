<?php

namespace App\Services;

use App\Models\CandidateProfile;
use App\Models\CandidateRecommendation;
use App\Models\Job;
use App\Models\User;
use App\Services\Ai\EmbeddingTextBuilder;
use App\Services\Ai\HybridMatchScorer;
use App\Services\Ai\OllamaEmbeddingService;
use App\Services\Ai\QdrantService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CandidateRecommendationService
{
    public function __construct(
        private readonly OllamaEmbeddingService $ollama,
        private readonly QdrantService $qdrant,
        private readonly EmbeddingTextBuilder $textBuilder,
        private readonly HybridMatchScorer $scorer,
        private readonly CandidateSearchability $searchability,
    ) {
    }

    /**
     * @param  Collection<int, Job>  $jobs
     * @param  array{job_id: int|string, position: string, location: string, experience_min: mixed, salary_min: mixed, salary_max: mixed}  $filters
     * @return array{candidates: Collection<int, CandidateProfile>, aiAvailable: bool}
     */
    public function recommend(
        Collection $jobs,
        ?Job $selectedJob,
        array $filters,
        string $manualPosition = '',
    ): array {
        $searchableIds = $this->searchability->candidateIds();
        if ($searchableIds === []) {
            return ['candidates' => collect(), 'aiAvailable' => (bool) config('ai.enabled')];
        }

        $isCustomPosition = $manualPosition !== ''
            && ($selectedJob === null || $manualPosition !== $selectedJob->title);

        if (! $isCustomPosition && $selectedJob === null && $jobs->isEmpty()) {
            $hasAnyManualFilter = filled($filters['location'] ?? null)
                || ($filters['experience_min'] ?? null) !== null && ($filters['experience_min'] ?? '') !== ''
                || ($filters['salary_min'] ?? null) !== null && ($filters['salary_min'] ?? '') !== ''
                || ($filters['salary_max'] ?? null) !== null && ($filters['salary_max'] ?? '') !== '';

            if (! $hasAnyManualFilter) {
                return ['candidates' => collect(), 'aiAvailable' => (bool) config('ai.enabled')];
            }

            return [
                'candidates' => $this->filterSearchableCandidatesFromDb($searchableIds, $filters),
                'aiAvailable' => (bool) config('ai.enabled'),
            ];
        }

        if (! $isCustomPosition) {
            return [
                'candidates' => $this->readFromDatabase($searchableIds, $jobs, $selectedJob, $filters),
                'aiAvailable' => (bool) config('ai.enabled'),
            ];
        }

        if (! config('ai.enabled')) {
            return [
                'candidates' => $this->fallbackKeywordSearch($manualPosition, $searchableIds, $filters),
                'aiAvailable' => false,
            ];
        }

        try {
            return [
                'candidates' => $this->searchByQueryText($manualPosition, $searchableIds, $filters),
                'aiAvailable' => true,
            ];
        } catch (\Throwable $exception) {
            Log::warning('AI CandidateRecommendation custom search fallback to DB', [
                'position' => $manualPosition,
                'error' => $exception->getMessage(),
            ]);

            return [
                'candidates' => $this->fallbackKeywordSearch($manualPosition, $searchableIds, $filters),
                'aiAvailable' => false,
            ];
        }
    }

    /**
     * Tính toán lại gợi ý ứng viên bằng AI cho toàn bộ tin tuyển dụng đang mở và lưu vào DB.
     *
     * @return array{processed: int, updated: int, skipped: int, failed: int}
     */
    public function refreshAll(?int $limit = null): array
    {
        $stats = ['processed' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

        if (! config('ai.enabled')) {
            return $stats;
        }

        $searchableIds = $this->searchability->candidateIds();

        if ($searchableIds === [] || Job::published()->doesntExist()) {
            CandidateRecommendation::where('status', CandidateRecommendation::STATUS_SUGGESTED)->delete();

            return $stats;
        }

        CandidateRecommendation::query()
            ->where('status', CandidateRecommendation::STATUS_SUGGESTED)
            ->where(fn ($query) => $query
                ->whereDoesntHave('job', fn ($q) => $q->published())
                ->orWhereNotIn('candidate_id', $searchableIds)
                ->orWhereDoesntHave('candidate.user', fn ($q) => $q->where('status', User::STATUS_ACTIVE)))
            ->delete();

        $limit = $limit ?? (int) config('ai.candidate_recommendations_limit', 60);
        $collectionsEnsured = false;

        Job::published()
            ->with(['company', 'industry.parent', 'skills'])
            ->chunkById(50, function (Collection $jobs) use (&$stats, &$collectionsEnsured, $searchableIds, $limit): void {
                $chunkIds = $jobs->pluck('id')->map(fn ($id) => (int) $id)->all();

                try {
                    $existingPoints = $this->qdrant->retrievePoints(
                        $this->qdrant->jobsCollection(),
                        $chunkIds,
                        true,
                    );
                } catch (\Throwable $exception) {
                    $stats['processed'] += $jobs->count();
                    $stats['failed'] += $jobs->count();
                    Log::warning('AI CandidateRecommendation batch retrievePoints failed', [
                        'job_ids' => $chunkIds,
                        'error' => $exception->getMessage(),
                    ]);

                    return;
                }

                foreach ($jobs as $job) {
                    $stats['processed']++;

                    try {
                        $this->computeAndStoreForJob(
                            $job,
                            $searchableIds,
                            $limit,
                            $existingPoints[(int) $job->id] ?? null,
                            $collectionsEnsured,
                        );
                        $stats['updated']++;
                    } catch (\Throwable $exception) {
                        $stats['failed']++;
                        Log::warning('AI CandidateRecommendation refresh failed for job', [
                            'job_id' => $job->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        return $stats;
    }

    /**
     * Tính toán lại gợi ý ứng viên bằng AI cho một tin tuyển dụng cụ thể.
     *
     * @param  array<int, int>|null  $searchableIds
     */
    public function refreshForJob(Job $job, ?array $searchableIds = null, ?int $limit = null): bool
    {
        if (! config('ai.enabled') || ! $job->exists) {
            return false;
        }

        $searchableIds ??= $this->searchability->candidateIds();
        if ($searchableIds === []) {
            $this->syncStoredRecommendations($job, []);

            return false;
        }

        $existing = $this->qdrant->retrievePoint(
            $this->qdrant->jobsCollection(),
            (int) $job->id,
            true,
        );
        $collectionsEnsured = false;

        $this->computeAndStoreForJob(
            $job,
            $searchableIds,
            $limit ?? (int) config('ai.candidate_recommendations_limit', 60),
            $existing,
            $collectionsEnsured,
        );

        return true;
    }

    /**
     * @param  array<int, int>  $searchableIds
     * @param  array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}|null  $existingPoint
     */
    private function computeAndStoreForJob(
        Job $job,
        array $searchableIds,
        int $limit,
        ?array $existingPoint,
        bool &$collectionsEnsured,
    ): void {
        $jobVector = $this->resolveJobVector($job, $existingPoint, $collectionsEnsured);

        $hits = $this->qdrant->search(
            $this->qdrant->candidatesCollection(),
            $jobVector,
            $limit,
            $this->candidateQdrantFilter(),
            (float) config('ai.min_similarity', 0.45),
        );

        if ($hits === []) {
            $this->syncStoredRecommendations($job, []);

            return;
        }

        $hitIds = array_values(array_intersect(
            array_unique(array_column($hits, 'id')),
            $searchableIds,
        ));

        if ($hitIds === []) {
            $this->syncStoredRecommendations($job, []);

            return;
        }

        $profiles = $this->loadCandidateProfiles($hitIds)->keyBy('id');
        $scoredForJob = [];

        foreach ($hits as $hit) {
            $candidate = $profiles->get($hit['id']);
            if (! $candidate) {
                continue;
            }

            $scored = $this->scorer->score($job, $candidate, (float) $hit['score']);
            $scoredForJob[] = [
                'candidate' => $candidate,
                'job' => $job,
                'score' => $scored['match_score'],
                'reasons' => $scored['reasons'],
                'details' => $scored['details'],
            ];
        }

        $this->syncStoredRecommendations($job, $scoredForJob);
    }

    /**
     * @param  array<int, int>  $searchableIds
     * @param  array<string, mixed>  $filters
     * @return Collection<int, CandidateProfile>
     */
    private function searchByQueryText(string $queryText, array $searchableIds, array $filters): Collection
    {
        $queryHash = hash('sha256', $queryText);
        $vector = Cache::remember('ai.query_embed.'.$queryHash, 300, fn () => $this->ollama->embed($queryText));
        $hits = Cache::remember('ai.query_hits.'.$queryHash, 180, fn () => $this->qdrant->search(
            $this->qdrant->candidatesCollection(),
            $vector,
            60,
            $this->candidateQdrantFilter(),
            (float) config('ai.min_similarity', 0.45),
        ));

        if ($hits === []) {
            return collect();
        }

        $hitIds = array_values(array_intersect(
            array_unique(array_column($hits, 'id')),
            $searchableIds,
        ));
        if ($hitIds === []) {
            return collect();
        }

        $profiles = $this->loadCandidateProfiles($hitIds)->keyBy('id');

        return collect($hits)
            ->map(function (array $hit) use ($profiles, $filters): ?CandidateProfile {
                $candidate = $profiles->get($hit['id']);
                if (! $candidate || ! $this->passesExtraFilters($candidate, $filters)) {
                    return null;
                }

                $score = round(max(0.0, min(1.0, (float) $hit['score'])) * 100.0, 2);
                $reasons = ['Khớp ngữ nghĩa AI với yêu cầu "'.$filters['position'].'"'];

                if (filled($filters['location'] ?? null) && filled($candidate->address)) {
                    $reasons[] = 'Địa điểm phù hợp';
                }
                if (($filters['experience_min'] ?? null) !== null && ($filters['experience_min'] ?? '') !== '' && $candidate->years_of_experience !== null) {
                    $reasons[] = 'Đạt kinh nghiệm yêu cầu';
                }
                if ((($filters['salary_min'] ?? null) !== null || ($filters['salary_max'] ?? null) !== null)
                    && ($candidate->desired_salary_min !== null || $candidate->desired_salary_max !== null)) {
                    $reasons[] = 'Mức lương mong muốn phù hợp';
                }

                return $this->decorateCandidate($candidate, $score, $reasons, null);
            })
            ->filter()
            ->sortByDesc('recommendation_score')
            ->values();
    }

    /**
     * @param  array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}|null  $existingPoint
     * @return array<int, float>
     */
    private function resolveJobVector(Job $job, ?array $existingPoint, bool &$collectionsEnsured): array
    {
        $built = $this->textBuilder->forJob($job);

        if ($existingPoint
            && ($existingPoint['payload']['content_hash'] ?? null) === $built['hash']
            && is_array($existingPoint['vector'] ?? null)
            && $existingPoint['vector'] !== []) {
            return array_map(fn ($v) => (float) $v, $existingPoint['vector']);
        }

        $vector = $this->ollama->embed($built['text']);
        if (! $collectionsEnsured) {
            $this->qdrant->ensureAllCollections();
            $collectionsEnsured = true;
        }
        $this->qdrant->upsertPoints($this->qdrant->jobsCollection(), [[
            'id' => (int) $job->id,
            'vector' => $vector,
            'payload' => $built['payload'],
        ]]);

        return $vector;
    }

    /**
     * @param  array<int, array{candidate: CandidateProfile, job: Job, score: float, reasons: array<int, string>, details: array<string, mixed>}>  $items
     */
    private function syncStoredRecommendations(Job $job, array $items): void
    {
        $now = now();
        $keptCandidateIds = [];

        DB::transaction(function () use ($job, $items, $now, &$keptCandidateIds): void {
            foreach ($items as $item) {
                $candidateId = (int) $item['candidate']->id;
                $keptCandidateIds[] = $candidateId;

                CandidateRecommendation::updateOrCreate(
                    [
                        'job_id' => $job->id,
                        'candidate_id' => $candidateId,
                    ],
                    [
                        'match_score' => $item['score'],
                        'match_reason' => implode(' · ', $item['reasons']),
                        'matching_details' => $item['details'],
                        'status' => CandidateRecommendation::STATUS_SUGGESTED,
                        'recommended_at' => $now,
                    ],
                );
            }

            CandidateRecommendation::where('job_id', $job->id)
                ->where('status', CandidateRecommendation::STATUS_SUGGESTED)
                ->when($keptCandidateIds !== [], fn ($query) => $query->whereNotIn('candidate_id', $keptCandidateIds))
                ->delete();
        });
    }

    /**
     * @param  array<int, int>  $searchableIds
     * @param  Collection<int, Job>  $jobs
     * @param  array<string, mixed>  $filters
     * @return Collection<int, CandidateProfile>
     */
    private function readFromDatabase(
        array $searchableIds,
        Collection $jobs,
        ?Job $selectedJob,
        array $filters,
    ): Collection {
        $targetJobIds = $selectedJob
            ? [(int) $selectedJob->id]
            : $jobs->pluck('id')->map(fn ($id) => (int) $id)->all();

        if ($targetJobIds === []) {
            return collect();
        }

        $records = CandidateRecommendation::query()
            ->where('status', CandidateRecommendation::STATUS_SUGGESTED)
            ->whereIn('job_id', $targetJobIds)
            ->whereIn('candidate_id', $searchableIds)
            ->whereHas('candidate.user', fn ($query) => $query->where('status', User::STATUS_ACTIVE))
            ->with([
                'job:id,title',
                'candidate' => fn ($query) => $query->with(['user', 'skills'])->withCount('skills'),
            ])
            ->orderByDesc('match_score')
            ->get();

        $bestByCandidate = [];
        foreach ($records as $record) {
            $candidate = $record->candidate;
            if (! $candidate || ! $this->passesExtraFilters($candidate, $filters)) {
                continue;
            }

            $candId = (int) $candidate->id;
            if (! isset($bestByCandidate[$candId]) || (float) $record->match_score > $bestByCandidate[$candId]['score']) {
                $reasons = array_values(array_filter(array_map('trim', explode('·', (string) $record->match_reason))));
                if ($record->job?->title) {
                    $reasons[] = 'Phù hợp với tin: '.$record->job->title;
                }
                $bestByCandidate[$candId] = [
                    'candidate' => $candidate,
                    'score' => (float) $record->match_score,
                    'reasons' => $reasons,
                    'job_title' => $record->job?->title,
                ];
            }
        }

        return collect($bestByCandidate)
            ->sortByDesc('score')
            ->values()
            ->map(fn (array $item) => $this->decorateCandidate(
                $item['candidate'],
                $item['score'],
                $item['reasons'],
                $item['job_title'],
            ));
    }

    /**
     * @param  array<int, int>  $searchableIds
     * @param  array<string, mixed>  $filters
     * @return Collection<int, CandidateProfile>
     */
    private function fallbackKeywordSearch(string $keyword, array $searchableIds, array $filters): Collection
    {
        $needle = $this->textBuilder->normalizeText($keyword);

        return $this->loadCandidateProfiles($searchableIds)
            ->filter(function (CandidateProfile $candidate) use ($needle, $filters): bool {
                if (! $this->passesExtraFilters($candidate, $filters)) {
                    return false;
                }

                $haystack = $this->textBuilder->normalizeText(implode(' ', [
                    $candidate->desired_position ?? '',
                    $candidate->summary ?? '',
                    $candidate->skills->pluck('name')->implode(' '),
                    $candidate->experiences->pluck('position')->implode(' '),
                ]));

                return $needle !== '' && str_contains($haystack, $needle);
            })
            ->map(fn (CandidateProfile $candidate) => $this->decorateCandidate(
                $candidate,
                60.0,
                ['Khớp từ khóa: '.$keyword],
                null,
            ))
            ->values();
    }

    /**
     * @param  array<int, int>  $searchableIds
     * @param  array<string, mixed>  $filters
     * @return Collection<int, CandidateProfile>
     */
    private function filterSearchableCandidatesFromDb(array $searchableIds, array $filters): Collection
    {
        return $this->loadCandidateProfiles($searchableIds)
            ->filter(fn (CandidateProfile $candidate) => $this->passesExtraFilters($candidate, $filters))
            ->map(fn (CandidateProfile $candidate) => $this->decorateCandidate(
                $candidate,
                null,
                ['Khớp bộ lọc tiêu chí'],
                null,
            ))
            ->values();
    }

    /**
     * @param  array<int, int>  $candidateIds
     * @return Collection<int, CandidateProfile>
     */
    private function loadCandidateProfiles(array $candidateIds): Collection
    {
        return CandidateProfile::query()
            ->whereIn('id', $candidateIds)
            ->whereHas('user', fn ($query) => $query->where('status', User::STATUS_ACTIVE))
            ->with(['user', 'skills', 'experiences'])
            ->withCount('skills')
            ->latest('updated_at')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function passesExtraFilters(CandidateProfile $candidate, array $filters): bool
    {
        $location = trim((string) ($filters['location'] ?? ''));
        if ($location !== '' && filled($candidate->address)) {
            $candLoc = $this->textBuilder->normalizeLocation($candidate->address);
            $targetLoc = $this->textBuilder->normalizeLocation($location);
            $rawCand = $this->textBuilder->normalizeText($candidate->address);
            $rawTarget = $this->textBuilder->normalizeText($location);

            if (! str_contains($candLoc, $targetLoc) && ! str_contains($rawCand, $rawTarget)) {
                return false;
            }
        }

        $expMin = $filters['experience_min'] ?? null;
        if ($expMin !== null && $expMin !== '' && $candidate->years_of_experience !== null) {
            if ((float) $candidate->years_of_experience < (float) $expMin) {
                return false;
            }
        }

        return $this->salaryMatches($candidate, $filters['salary_min'] ?? null, $filters['salary_max'] ?? null);
    }

    private function salaryMatches(CandidateProfile $candidate, mixed $salaryMin, mixed $salaryMax): bool
    {
        if (($salaryMin === null || $salaryMin === '') && ($salaryMax === null || $salaryMax === '')) {
            return true;
        }
        if ($candidate->desired_salary_min === null && $candidate->desired_salary_max === null) {
            return true;
        }

        $targetMin = ($salaryMin !== null && $salaryMin !== '') ? (float) $salaryMin : 0.0;
        $targetMax = ($salaryMax !== null && $salaryMax !== '') ? (float) $salaryMax : INF;
        $candidateMin = $candidate->desired_salary_min !== null ? (float) $candidate->desired_salary_min : 0.0;
        $candidateMax = $candidate->desired_salary_max !== null ? (float) $candidate->desired_salary_max : INF;

        return $candidateMin <= $targetMax && $targetMin <= $candidateMax;
    }

    /**
     * @param  array<int, string>  $reasons
     */
    private function decorateCandidate(
        CandidateProfile $candidate,
        ?float $score,
        array $reasons,
        ?string $matchedJobTitle,
    ): CandidateProfile {
        $candidate->recommendation_score = $score;
        $candidate->recommendation_reasons = array_values(array_unique($reasons));
        $candidate->matched_job_title = $matchedJobTitle;

        return $candidate;
    }

    /**
     * @return array<string, mixed>
     */
    private function candidateQdrantFilter(): array
    {
        return [
            'must' => [
                ['key' => 'user_status', 'match' => ['value' => User::STATUS_ACTIVE]],
                ['key' => 'is_searchable', 'match' => ['value' => true]],
            ],
        ];
    }
}
