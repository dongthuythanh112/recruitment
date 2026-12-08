<?php

namespace App\Services\Ai;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class QdrantService
{
    public function jobsCollection(): string
    {
        return (string) config('ai.qdrant.collection_prefix', 'recruitment_').'jobs';
    }

    public function candidatesCollection(): string
    {
        return (string) config('ai.qdrant.collection_prefix', 'recruitment_').'candidates';
    }

    /**
     * @return array{ok: bool, collections: array<int, string>, error: ?string}
     */
    public function healthCheck(): array
    {
        try {
            $response = $this->client()->get("{$this->baseUrl()}/collections");
            if (! $response->successful()) {
                return [
                    'ok' => false,
                    'collections' => [],
                    'error' => "HTTP {$response->status()}: {$response->body()}",
                ];
            }

            $collections = collect($response->json('result.collections', []))
                ->pluck('name')
                ->filter()
                ->values()
                ->all();

            return [
                'ok' => true,
                'collections' => $collections,
                'error' => null,
            ];
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'collections' => [],
                'error' => $exception->getMessage(),
            ];
        }
    }

    /**
     * @return array{exists: bool, points_count: int}
     */
    public function collectionStats(string $name): array
    {
        $response = $this->client()->get("{$this->baseUrl()}/collections/{$name}");
        if ($response->status() === 404) {
            return ['exists' => false, 'points_count' => 0];
        }

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant collection stats failed for {$name}: HTTP {$response->status()} {$response->body()}");
        }

        return [
            'exists' => true,
            'points_count' => (int) ($response->json('result.points_count') ?? 0),
        ];
    }

    public function collectionExists(string $name): bool
    {
        $response = $this->client()->get("{$this->baseUrl()}/collections/{$name}");
        if ($response->status() === 404) {
            return false;
        }

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant collection check failed for {$name}: HTTP {$response->status()} {$response->body()}");
        }

        return true;
    }

    public function ensureCollection(string $name, int $vectorSize): void
    {
        if ($this->collectionExists($name)) {
            return;
        }

        $response = $this->client()->put("{$this->baseUrl()}/collections/{$name}", [
            'vectors' => [
                'size' => $vectorSize,
                'distance' => 'Cosine',
            ],
        ]);

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant create collection {$name} failed: HTTP {$response->status()} {$response->body()}");
        }
    }

    public function deleteCollection(string $name): void
    {
        if (! $this->collectionExists($name)) {
            return;
        }

        $response = $this->client()->delete("{$this->baseUrl()}/collections/{$name}");
        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException("Qdrant delete collection {$name} failed: HTTP {$response->status()} {$response->body()}");
        }
    }

    public function createPayloadIndex(string $collection, string $field, string $schema): void
    {
        $response = $this->client()->put("{$this->baseUrl()}/collections/{$collection}/index?wait=true", [
            'field_name' => $field,
            'field_schema' => $schema,
        ]);

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant create payload index {$collection}.{$field} failed: HTTP {$response->status()} {$response->body()}");
        }
    }

    public function ensureAllCollections(): void
    {
        $vectorSize = (int) config('ai.ollama.vector_size', 1024);

        $jobs = $this->jobsCollection();
        $this->ensureCollection($jobs, $vectorSize);
        foreach ([
            'status' => 'keyword',
            'deadline_ts' => 'integer',
            'company_id' => 'integer',
            'created_by' => 'integer',
            'industry_id' => 'integer',
            'location_normalized' => 'keyword',
            'workplace_type' => 'keyword',
            'experience_years' => 'float',
            'salary_min' => 'float',
            'salary_max' => 'float',
        ] as $field => $schema) {
            $this->createPayloadIndex($jobs, $field, $schema);
        }

        $candidates = $this->candidatesCollection();
        $this->ensureCollection($candidates, $vectorSize);
        foreach ([
            'user_status' => 'keyword',
            'is_searchable' => 'bool',
            'location_normalized' => 'keyword',
            'years_of_experience' => 'float',
            'desired_salary_min' => 'float',
            'desired_salary_max' => 'float',
        ] as $field => $schema) {
            $this->createPayloadIndex($candidates, $field, $schema);
        }
    }

    /**
     * @param  array<int, array{id: int, vector: array<int, float>, payload: array<string, mixed>}>  $points
     */
    public function upsertPoints(string $collection, array $points): void
    {
        if ($points === []) {
            return;
        }

        $response = $this->client()->put("{$this->baseUrl()}/collections/{$collection}/points?wait=true", [
            'points' => array_values($points),
        ]);

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant upsert failed on {$collection}: HTTP {$response->status()} {$response->body()}");
        }
    }

    /**
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $payload
     */
    public function setPayload(string $collection, array $ids, array $payload): void
    {
        if ($ids === [] || $payload === []) {
            return;
        }

        $response = $this->client()->post("{$this->baseUrl()}/collections/{$collection}/points/payload?wait=true", [
            'payload' => $payload,
            'points' => array_values($ids),
        ]);

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException("Qdrant setPayload failed on {$collection}: HTTP {$response->status()} {$response->body()}");
        }
    }

    /**
     * @param  array<int, int>  $ids
     */
    public function deletePoints(string $collection, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $response = $this->client()->post("{$this->baseUrl()}/collections/{$collection}/points/delete?wait=true", [
            'points' => array_values($ids),
        ]);

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException("Qdrant deletePoints failed on {$collection}: HTTP {$response->status()} {$response->body()}");
        }
    }

    /**
     * @return array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}|null
     */
    public function retrievePoint(string $collection, int $id, bool $withVector = true): ?array
    {
        $points = $this->retrievePoints($collection, [$id], $withVector);

        return $points[$id] ?? null;
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array{id: int|string, payload: array<string, mixed>, vector?: array<int, float>}>
     */
    public function retrievePoints(string $collection, array $ids, bool $withVector = false): array
    {
        if ($ids === []) {
            return [];
        }

        $response = $this->client()->post("{$this->baseUrl()}/collections/{$collection}/points", [
            'ids' => array_values($ids),
            'with_payload' => true,
            'with_vector' => $withVector,
        ]);

        if ($response->status() === 404) {
            return [];
        }

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant retrievePoints failed on {$collection}: HTTP {$response->status()} {$response->body()}");
        }

        $result = $response->json('result', []);
        if (! is_array($result)) {
            return [];
        }

        $mapped = [];
        foreach ($result as $item) {
            if (is_array($item) && isset($item['id'])) {
                $mapped[(int) $item['id']] = $item;
            }
        }

        return $mapped;
    }

    /**
     * @param  array<int, float>  $vector
     * @param  array<string, mixed>|null  $filter
     * @return array<int, array{id: int, score: float, payload: array<string, mixed>}>
     */
    public function search(
        string $collection,
        array $vector,
        int $limit = 50,
        ?array $filter = null,
        ?float $scoreThreshold = null,
    ): array {
        $body = [
            'vector' => array_values($vector),
            'limit' => $limit,
            'with_payload' => true,
        ];

        if ($filter !== null && $filter !== []) {
            $body['filter'] = $filter;
        }
        if ($scoreThreshold !== null) {
            $body['score_threshold'] = $scoreThreshold;
        }

        $response = $this->client()->post("{$this->baseUrl()}/collections/{$collection}/points/search", $body);

        if ($response->status() === 404) {
            return [];
        }

        if (! $response->successful()) {
            throw new RuntimeException("Qdrant search failed on {$collection}: HTTP {$response->status()} {$response->body()}");
        }

        $results = $response->json('result', []);
        if (! is_array($results)) {
            return [];
        }

        return array_values(array_map(fn (array $item): array => [
            'id' => (int) ($item['id'] ?? 0),
            'score' => (float) ($item['score'] ?? 0.0),
            'payload' => is_array($item['payload'] ?? null) ? $item['payload'] : [],
        ], $results));
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('ai.qdrant.url'), '/');
    }

    private function client(): PendingRequest
    {
        $request = Http::connectTimeout((int) config('ai.qdrant.connect_timeout', 3))
            ->timeout((int) config('ai.qdrant.timeout', 10))
            ->acceptJson();

        $apiKey = config('ai.qdrant.api_key');
        if (filled($apiKey)) {
            $request = $request->withHeaders(['api-key' => (string) $apiKey]);
        }

        return $request;
    }
}
