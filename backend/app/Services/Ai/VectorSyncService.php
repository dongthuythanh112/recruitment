<?php

namespace App\Services\Ai;

use App\Jobs\Ai\SyncCandidateEmbedding;
use App\Jobs\Ai\SyncJobEmbedding;
use App\Models\CandidateProfile;
use App\Models\Job;
use App\Services\CandidateSearchability;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class VectorSyncService
{
    public function __construct(
        private readonly OllamaEmbeddingService $ollama,
        private readonly QdrantService $qdrant,
        private readonly EmbeddingTextBuilder $textBuilder,
        private readonly CandidateSearchability $searchability,
    ) {
    }

    public function dispatchJobSync(int $jobId): void
    {
        if (! config('ai.enabled')) {
            return;
        }

        if (config('ai.sync_mode') === 'queue') {
            SyncJobEmbedding::dispatch($jobId);

            return;
        }

        $this->safeRun('sync job embedding', ['job_id' => $jobId], fn () => $this->syncJobNow($jobId));
    }

    public function dispatchJobDelete(int $jobId): void
    {
        if (! config('ai.enabled')) {
            return;
        }

        $this->safeRun('delete job embedding', ['job_id' => $jobId], fn () => $this->deleteJobPoint($jobId));
    }

    public function dispatchCandidateSync(int $candidateId): void
    {
        if (! config('ai.enabled')) {
            return;
        }

        if (config('ai.sync_mode') === 'queue') {
            SyncCandidateEmbedding::dispatch($candidateId);

            return;
        }

        $this->safeRun('sync candidate embedding', ['candidate_id' => $candidateId], fn () => $this->syncCandidateNow($candidateId));
    }

    public function dispatchCandidatePayloadSync(int $candidateId): void
    {
        if (! config('ai.enabled')) {
            return;
        }

        $this->safeRun('sync candidate payload', ['candidate_id' => $candidateId], fn () => $this->syncCandidatePayloadNow($candidateId));
    }

    public function dispatchCandidateDelete(int $candidateId): void
    {
        if (! config('ai.enabled')) {
            return;
        }

        $this->safeRun('delete candidate embedding', ['candidate_id' => $candidateId], fn () => $this->deleteCandidatePoint($candidateId));
    }

    public function syncJobNow(int $jobId, bool $force = false): bool
    {
        $job = Job::with(['company', 'industry.parent', 'skills'])->find($jobId);
        if (! $job) {
            $this->deleteJobPoint($jobId);

            return false;
        }

        $collection = $this->qdrant->jobsCollection();
        $this->qdrant->ensureAllCollections();

        $built = $this->textBuilder->forJob($job);

        if (! $force) {
            $existing = $this->qdrant->retrievePoint($collection, (int) $job->id, false);
            if ($existing && ($existing['payload']['content_hash'] ?? null) === $built['hash']) {
                $this->qdrant->setPayload($collection, [(int) $job->id], $built['payload']);

                return true;
            }
        }

        $vector = $this->ollama->embed($built['text']);
        $this->qdrant->upsertPoints($collection, [[
            'id' => (int) $job->id,
            'vector' => $vector,
            'payload' => $built['payload'],
        ]]);

        return true;
    }

    public function syncCandidateNow(int $candidateId, bool $force = false): bool
    {
        $candidate = CandidateProfile::with([
            'user',
            'skills',
            'experiences' => fn ($query) => $query->orderByDesc('start_date'),
            'educations' => fn ($query) => $query->orderByDesc('start_date'),
        ])->find($candidateId);

        if (! $candidate) {
            $this->deleteCandidatePoint($candidateId);

            return false;
        }

        $collection = $this->qdrant->candidatesCollection();
        $this->qdrant->ensureAllCollections();

        $isSearchable = $this->searchability->isEnabled((int) $candidate->id);
        $built = $this->textBuilder->forCandidate($candidate, $isSearchable);

        if (! $built['has_content']) {
            $this->qdrant->deletePoints($collection, [(int) $candidate->id]);

            return false;
        }

        if (! $force) {
            $existing = $this->qdrant->retrievePoint($collection, (int) $candidate->id, false);
            if ($existing && ($existing['payload']['content_hash'] ?? null) === $built['hash']) {
                $this->qdrant->setPayload($collection, [(int) $candidate->id], $built['payload']);

                return true;
            }
        }

        $vector = $this->ollama->embed($built['text']);
        $this->qdrant->upsertPoints($collection, [[
            'id' => (int) $candidate->id,
            'vector' => $vector,
            'payload' => $built['payload'],
        ]]);

        return true;
    }

    public function syncCandidatePayloadNow(int $candidateId): bool
    {
        $candidate = CandidateProfile::with('user')->find($candidateId);
        if (! $candidate) {
            $this->deleteCandidatePoint($candidateId);

            return false;
        }

        $collection = $this->qdrant->candidatesCollection();
        $existing = $this->qdrant->retrievePoint($collection, (int) $candidate->id, false);
        if (! $existing) {
            return $this->syncCandidateNow($candidateId);
        }

        $this->qdrant->setPayload($collection, [(int) $candidate->id], [
            'is_searchable' => $this->searchability->isEnabled((int) $candidate->id),
            'user_status' => (string) ($candidate->user?->status ?? 'active'),
        ]);

        return true;
    }

    public function deleteJobPoint(int $jobId): void
    {
        $this->qdrant->deletePoints($this->qdrant->jobsCollection(), [$jobId]);
    }

    public function deleteCandidatePoint(int $candidateId): void
    {
        $this->qdrant->deletePoints($this->qdrant->candidatesCollection(), [$candidateId]);
    }

    /**
     * @param  Collection<int, Job>  $jobs
     */
    public function batchSyncJobs(Collection $jobs, bool $force = false): int
    {
        if ($jobs->isEmpty()) {
            return 0;
        }

        $collection = $this->qdrant->jobsCollection();
        $this->qdrant->ensureAllCollections();
        $synced = 0;

        foreach ($jobs->chunk(16) as $chunk) {
            $existingPoints = $force
                ? []
                : $this->qdrant->retrievePoints($collection, $chunk->pluck('id')->map(fn ($id) => (int) $id)->all(), false);

            $toEmbed = [];
            foreach ($chunk as $job) {
                $built = $this->textBuilder->forJob($job);
                $existing = $existingPoints[(int) $job->id] ?? null;

                if ($existing && ($existing['payload']['content_hash'] ?? null) === $built['hash']) {
                    $this->qdrant->setPayload($collection, [(int) $job->id], $built['payload']);
                    $synced++;
                    continue;
                }

                $toEmbed[] = ['id' => (int) $job->id, 'built' => $built];
            }

            if ($toEmbed !== []) {
                $vectors = $this->ollama->embedBatch(array_map(fn (array $item) => $item['built']['text'], $toEmbed));
                $points = [];
                foreach ($toEmbed as $index => $item) {
                    $points[] = [
                        'id' => $item['id'],
                        'vector' => $vectors[$index],
                        'payload' => $item['built']['payload'],
                    ];
                }
                $this->qdrant->upsertPoints($collection, $points);
                $synced += count($points);
            }
        }

        return $synced;
    }

    /**
     * @param  Collection<int, CandidateProfile>  $candidates
     */
    public function batchSyncCandidates(Collection $candidates, bool $force = false): int
    {
        if ($candidates->isEmpty()) {
            return 0;
        }

        $collection = $this->qdrant->candidatesCollection();
        $this->qdrant->ensureAllCollections();
        $synced = 0;

        foreach ($candidates->chunk(16) as $chunk) {
            $existingPoints = $force
                ? []
                : $this->qdrant->retrievePoints($collection, $chunk->pluck('id')->map(fn ($id) => (int) $id)->all(), false);

            $toEmbed = [];
            $toDelete = [];

            foreach ($chunk as $candidate) {
                $isSearchable = $this->searchability->isEnabled((int) $candidate->id);
                $built = $this->textBuilder->forCandidate($candidate, $isSearchable);

                if (! $built['has_content']) {
                    $toDelete[] = (int) $candidate->id;
                    continue;
                }

                $existing = $existingPoints[(int) $candidate->id] ?? null;
                if ($existing && ($existing['payload']['content_hash'] ?? null) === $built['hash']) {
                    $this->qdrant->setPayload($collection, [(int) $candidate->id], $built['payload']);
                    $synced++;
                    continue;
                }

                $toEmbed[] = ['id' => (int) $candidate->id, 'built' => $built];
            }

            if ($toDelete !== []) {
                $this->qdrant->deletePoints($collection, $toDelete);
            }

            if ($toEmbed !== []) {
                $vectors = $this->ollama->embedBatch(array_map(fn (array $item) => $item['built']['text'], $toEmbed));
                $points = [];
                foreach ($toEmbed as $index => $item) {
                    $points[] = [
                        'id' => $item['id'],
                        'vector' => $vectors[$index],
                        'payload' => $item['built']['payload'],
                    ];
                }
                $this->qdrant->upsertPoints($collection, $points);
                $synced += count($points);
            }
        }

        return $synced;
    }

    private function safeRun(string $action, array $context, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $exception) {
            Log::warning("AI VectorSync failed ({$action})", [
                ...$context,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
