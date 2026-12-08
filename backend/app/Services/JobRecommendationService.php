<?php

namespace App\Services;

use App\Models\CandidateProfile;
use App\Models\Job;
use App\Models\JobRecommendation;
use App\Models\User;
use App\Services\Ai\EmbeddingTextBuilder;
use App\Services\Ai\HybridMatchScorer;
use App\Services\Ai\OllamaEmbeddingService;
use App\Services\Ai\QdrantService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JobRecommendationService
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
     * @return array{
     *     matched: Collection<int, array{job: Job, score: float, reasons: array<int, string>, applied: bool}>,
     *     featured: Collection<int, Job>,
     *     hasProfile: bool,
     *     aiAvailable: bool
     * }
     */
    public function recommend(?CandidateProfile $candidate, int $limit = 6): array
    {
        $matched = collect();
        $hasProfile = false;
        $aiAvailable = (bool) config('ai.enabled');
        $appliedJobIds = [];

        if ($candidate && $candidate->exists) {
            $appliedJobIds = $candidate->applications()
                ->where('status', '!=', 'withdrawn')
                ->pluck('job_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $hasProfile = $this->hasCandidateProfileContent($candidate);

            if ($hasProfile) {
                $matched = $this->readFromDatabase($candidate, $limit, $appliedJobIds);
            }
        }

        $matchedIds = $matched->pluck('job.id')->map(fn ($id) => (int) $id)->all();

        $featured = Job::published()
            ->with(['company', 'industry'])
            ->withCount('applications')
            ->when($matchedIds !== [], fn ($query) => $query->whereNotIn('id', $matchedIds))
            ->orderByDesc('applications_count')
            ->orderByDesc('published_at')
            ->limit($limit)
            ->get();

        return [
            'matched' => $matched,
            'featured' => $featured,
            'hasProfile' => $hasProfile,
            'aiAvailable' => $aiAvailable,
        ];
    }

    /**
     * Tính toán lại gợi ý việc làm bằng AI cho toàn bộ ứng viên đang hoạt động và lưu vào DB.
     *
     * @return array{processed: int, updated: int, skipped: int, failed: int}
     */
    public function refreshAll(?int $limit = null): array
    {
        $stats = ['processed' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0];

        if (! config('ai.enabled')) {
            return $stats;
        }

        if (Job::published()->doesntExist()) {
            JobRecommendation::where('status', JobRecommendation::STATUS_SUGGESTED)->delete();

            return $stats;
        }

        JobRecommendation::query()
            ->where('status', JobRecommendation::STATUS_SUGGESTED)
            ->where(fn ($query) => $query
                ->whereDoesntHave('job', fn ($q) => $q->published())
                ->orWhereDoesntHave('candidate.user', fn ($q) => $q->where('status', User::STATUS_ACTIVE)))
            ->delete();

        $limit = $limit ?? (int) config('ai.job_recommendations_limit', 20);
        $searchableSet = array_flip($this->searchability->candidateIds());
        $collectionsEnsured = false;

        CandidateProfile::query()
            ->whereHas('user', fn ($query) => $query->where('status', User::STATUS_ACTIVE))
            ->with([
                'user',
                'skills',
                'experiences' => fn ($query) => $query->orderByDesc('start_date'),
                'educations' => fn ($query) => $query->orderByDesc('start_date'),
            ])
            ->chunkById(50, function (Collection $candidates) use (&$stats, &$collectionsEnsured, $limit, $searchableSet): void {
                $chunkIds = $candidates->pluck('id')->map(fn ($id) => (int) $id)->all();

                try {
                    $existingPoints = $this->qdrant->retrievePoints(
                        $this->qdrant->candidatesCollection(),
                        $chunkIds,
                        true,
                    );
                } catch (\Throwable $exception) {
                    $stats['processed'] += $candidates->count();
                    $stats['failed'] += $candidates->count();
                    Log::warning('AI JobRecommendation batch retrievePoints failed', [
                        'candidate_ids' => $chunkIds,
                        'error' => $exception->getMessage(),
                    ]);

                    return;
                }

                foreach ($candidates as $candidate) {
                    $stats['processed']++;
                    $built = $this->textBuilder->forCandidate(
                        $candidate,
                        isset($searchableSet[(int) $candidate->id]),
                    );

                    if (! $built['has_content']) {
                        $this->syncStoredRecommendations($candidate, collect());
                        $stats['skipped']++;
                        continue;
                    }

                    try {
                        $this->computeAndStoreForCandidate(
                            $candidate,
                            $built,
                            $limit,
                            $existingPoints[(int) $candidate->id] ?? null,
                            $collectionsEnsured,
                        );
                        $stats['updated']++;
                    } catch (\Throwable $exception) {
                        $stats['failed']++;
                        Log::warning('AI JobRecommendation refresh failed for candidate', [
                            'candidate_id' => $candidate->id,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }
            });

        return $stats;
    }

    /**
     * Tính toán lại gợi ý việc làm bằng AI cho một ứng viên cụ thể.
     */
    public function refreshForCandidate(CandidateProfile $candidate, ?int $limit = null): bool
    {
        if (! config('ai.enabled') || ! $candidate->exists) {
            return false;
        }

        $built = $this->textBuilder->forCandidate(
            $candidate,
            $this->searchability->isEnabled((int) $candidate->id),
        );

        if (! $built['has_content']) {
            $this->syncStoredRecommendations($candidate, collect());

            return false;
        }

        $existing = $this->qdrant->retrievePoint(
            $this->qdrant->candidatesCollection(),
            (int) $candidate->id,
            true,
        );
        $collectionsEnsured = false;

        $this->computeAndStoreForCandidate(
            $candidate,
            $built,
            $limit ?? (int) config('ai.job_recommendations_limit', 20),
            $existing,
            $collectionsEnsured,
        );

        return true;
    }

    private function hasCandidateProfileContent(CandidateProfile $candidate): bool
    {
        if (trim(strip_tags((string) $candidate->desired_position)) !== ''
            || trim(strip_tags((string) $candidate->summary)) !== '') {
            return true;
        }

        return $this->textBuilder->forCandidate($candidate, false)['has_content'];
    }

    /**
     * @param  array{text: string, hash: string, has_content: bool, payload: array<string, mixed>}  $built
     * @param  array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}|null  $existingPoint
     */
    private function computeAndStoreForCandidate(
        CandidateProfile $candidate,
        array $built,
        int $limit,
        ?array $existingPoint,
        bool &$collectionsEnsured,
    ): void {
        $vector = $this->resolveCandidateVector($candidate, $built, $existingPoint, $collectionsEnsured);

        $filter = [
            'must' => [
                ['key' => 'status', 'match' => ['value' => Job::STATUS_APPROVED]],
                [
                    'should' => [
                        ['is_null' => ['key' => 'deadline_ts']],
                        ['key' => 'deadline_ts', 'range' => ['gte' => today()->startOfDay()->timestamp]],
                    ],
                ],
            ],
        ];

        $searchLimit = min(100, max($limit * 3, 24));
        $hits = $this->qdrant->search(
            $this->qdrant->jobsCollection(),
            $vector,
            $searchLimit,
            $filter,
            (float) config('ai.min_similarity', 0.45),
        );

        if ($hits === []) {
            $this->syncStoredRecommendations($candidate, collect());

            return;
        }

        $hitIds = array_values(array_unique(array_column($hits, 'id')));
        $jobs = Job::published()
            ->with(['company', 'industry', 'skills'])
            ->withCount('applications')
            ->whereIn('id', $hitIds)
            ->get()
            ->keyBy('id');

        $candidate->loadMissing('skills');
        $minMatchScore = (float) config('ai.min_job_match_score', 60.0);

        $scored = collect($hits)
            ->map(function (array $hit) use ($jobs, $candidate): ?array {
                $job = $jobs->get($hit['id']);
                if (! $job) {
                    return null;
                }

                $result = $this->scorer->score($job, $candidate, (float) $hit['score']);

                return [
                    'job' => $job,
                    'score' => $result['match_score'],
                    'reasons' => $result['reasons'],
                ];
            })
            ->filter(fn (?array $item): bool => $item !== null && $item['score'] > $minMatchScore)
            ->sortByDesc('score')
            ->take($limit)
            ->values();

        $this->syncStoredRecommendations($candidate, $scored);
    }

    /**
     * @param  array{text: string, hash: string, has_content: bool, payload: array<string, mixed>}  $built
     * @param  array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}|null  $existingPoint
     * @return array<int, float>
     */
    private function resolveCandidateVector(
        CandidateProfile $candidate,
        array $built,
        ?array $existingPoint,
        bool &$collectionsEnsured,
    ): array {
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
        $this->qdrant->upsertPoints($this->qdrant->candidatesCollection(), [[
            'id' => (int) $candidate->id,
            'vector' => $vector,
            'payload' => $built['payload'],
        ]]);

        return $vector;
    }

    /**
     * @param  Collection<int, array{job: Job, score: float, reasons: array<int, string>}>  $scored
     */
    private function syncStoredRecommendations(CandidateProfile $candidate, Collection $scored): void
    {
        $now = now();
        $keptJobIds = [];

        DB::transaction(function () use ($candidate, $scored, $now, &$keptJobIds): void {
            foreach ($scored as $item) {
                $jobId = (int) $item['job']->id;
                $keptJobIds[] = $jobId;

                JobRecommendation::updateOrCreate(
                    [
                        'candidate_id' => $candidate->id,
                        'job_id' => $jobId,
                    ],
                    [
                        'match_score' => $item['score'],
                        'match_reason' => implode(' · ', $item['reasons']),
                        'status' => JobRecommendation::STATUS_SUGGESTED,
                        'recommended_at' => $now,
                    ],
                );
            }

            JobRecommendation::where('candidate_id', $candidate->id)
                ->where('status', JobRecommendation::STATUS_SUGGESTED)
                ->when($keptJobIds !== [], fn ($query) => $query->whereNotIn('job_id', $keptJobIds))
                ->delete();
        });
    }

    /**
     * @param  array<int, int>  $appliedJobIds
     * @return Collection<int, array{job: Job, score: float, reasons: array<int, string>, applied: bool}>
     */
    private function readFromDatabase(CandidateProfile $candidate, int $limit, array $appliedJobIds): Collection
    {
        $minMatchScore = (float) config('ai.min_job_match_score', 60.0);

        return JobRecommendation::query()
            ->where('candidate_id', $candidate->id)
            ->where('status', JobRecommendation::STATUS_SUGGESTED)
            ->where('match_score', '>', $minMatchScore)
            ->whereHas('job', fn ($query) => $query->published())
            ->with(['job' => fn ($query) => $query->with(['company', 'industry'])->withCount('applications')])
            ->orderByDesc('match_score')
            ->limit($limit)
            ->get()
            ->map(function (JobRecommendation $recommendation) use ($appliedJobIds): ?array {
                if (! $recommendation->job) {
                    return null;
                }

                $reasons = array_values(array_filter(array_map(
                    'trim',
                    explode('·', (string) $recommendation->match_reason),
                )));

                return [
                    'job' => $recommendation->job,
                    'score' => (float) ($recommendation->match_score ?? 0),
                    'reasons' => $reasons,
                    'applied' => in_array((int) $recommendation->job->id, $appliedJobIds, true),
                ];
            })
            ->filter()
            ->values();
    }
}
