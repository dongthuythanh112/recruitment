<?php

namespace App\Services;

use App\Models\CandidateProfile;
use App\Models\Job;
use App\Models\JobRecommendation;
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

            $isSearchable = $this->searchability->isEnabled((int) $candidate->id);
            $built = $this->textBuilder->forCandidate($candidate, $isSearchable);
            $hasProfile = $built['has_content'];

            if ($hasProfile) {
                if (config('ai.enabled')) {
                    try {
                        $matched = $this->recommendWithAi($candidate, $built, $limit, $appliedJobIds);
                    } catch (\Throwable $exception) {
                        $aiAvailable = false;
                        Log::warning('AI JobRecommendation fallback to cached DB recommendations', [
                            'candidate_id' => $candidate->id,
                            'error' => $exception->getMessage(),
                        ]);
                        $matched = $this->fallbackFromDatabase($candidate, $limit, $appliedJobIds);
                    }
                } else {
                    $aiAvailable = false;
                    $matched = $this->fallbackFromDatabase($candidate, $limit, $appliedJobIds);
                }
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
     * @param  array{text: string, hash: string, has_content: bool, payload: array<string, mixed>}  $built
     * @param  array<int, int>  $appliedJobIds
     * @return Collection<int, array{job: Job, score: float, reasons: array<int, string>, applied: bool}>
     */
    private function recommendWithAi(
        CandidateProfile $candidate,
        array $built,
        int $limit,
        array $appliedJobIds,
    ): Collection {
        $vector = $this->resolveCandidateVector($candidate, $built);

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

            return collect();
        }

        $hitIds = array_values(array_unique(array_column($hits, 'id')));
        $jobs = Job::published()
            ->with(['company', 'industry', 'skills'])
            ->withCount('applications')
            ->whereIn('id', $hitIds)
            ->get()
            ->keyBy('id');

        $candidate->loadMissing('skills');

        $scored = collect($hits)
            ->map(function (array $hit) use ($jobs, $candidate, $appliedJobIds): ?array {
                $job = $jobs->get($hit['id']);
                if (! $job) {
                    return null;
                }

                $result = $this->scorer->score($job, $candidate, (float) $hit['score']);

                return [
                    'job' => $job,
                    'score' => $result['match_score'],
                    'reasons' => $result['reasons'],
                    'applied' => in_array((int) $job->id, $appliedJobIds, true),
                ];
            })
            ->filter()
            ->sortByDesc('score')
            ->take($limit)
            ->values();

        $this->syncStoredRecommendations($candidate, $scored);

        return $scored;
    }

    /**
     * @param  array{text: string, hash: string, has_content: bool, payload: array<string, mixed>}  $built
     * @return array<int, float>
     */
    private function resolveCandidateVector(CandidateProfile $candidate, array $built): array
    {
        $collection = $this->qdrant->candidatesCollection();
        $existing = $this->qdrant->retrievePoint($collection, (int) $candidate->id, true);

        if ($existing
            && ($existing['payload']['content_hash'] ?? null) === $built['hash']
            && is_array($existing['vector'] ?? null)
            && $existing['vector'] !== []) {
            return array_map(fn ($v) => (float) $v, $existing['vector']);
        }

        $vector = $this->ollama->embed($built['text']);
        $this->qdrant->ensureAllCollections();
        $this->qdrant->upsertPoints($collection, [[
            'id' => (int) $candidate->id,
            'vector' => $vector,
            'payload' => $built['payload'],
        ]]);

        return $vector;
    }

    /**
     * @param  Collection<int, array{job: Job, score: float, reasons: array<int, string>, applied: bool}>  $scored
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
    private function fallbackFromDatabase(CandidateProfile $candidate, int $limit, array $appliedJobIds): Collection
    {
        return JobRecommendation::query()
            ->where('candidate_id', $candidate->id)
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
