<?php

namespace Tests\Feature\Ai;

use App\Services\Ai\OllamaEmbeddingService;
use App\Services\Ai\QdrantService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class AiServicesTest extends TestCase
{
    public function test_ollama_embeds_single_and_batch_and_validates_dimensions(): void
    {
        config([
            'ai.ollama.base_url' => 'http://localhost:11434',
            'ai.ollama.embed_model' => 'bge-m3',
            'ai.ollama.vector_size' => 1024,
        ]);

        $vector = array_fill(0, 1024, 0.05);

        Http::fake([
            'http://localhost:11434/api/embed' => function (Request $request) use ($vector) {
                $input = $request->data()['input'] ?? null;
                $embeddings = is_array($input) ? array_fill(0, count($input), $vector) : [$vector];

                return Http::response(['embeddings' => $embeddings], 200);
            },
        ]);

        $ollama = app(OllamaEmbeddingService::class);
        $single = $ollama->embed('Lập trình viên Laravel');
        $batch = $ollama->embedBatch(['Job 1', 'Job 2']);

        $this->assertCount(1024, $single);
        $this->assertCount(2, $batch);
        $this->assertCount(1024, $batch[1]);
    }

    public function test_ollama_throws_on_unexpected_vector_dimensions(): void
    {
        config(['ai.ollama.vector_size' => 1024]);

        Http::fake([
            '*/api/embed' => Http::response(['embeddings' => [[0.1, 0.2]]], 200),
        ]);

        $this->expectException(RuntimeException::class);
        app(OllamaEmbeddingService::class)->embed('test');
    }

    public function test_qdrant_initializes_collections_and_omits_api_key_when_empty(): void
    {
        config([
            'ai.qdrant.url' => 'https://qdrant.dongdongshop.store',
            'ai.qdrant.api_key' => '',
            'ai.qdrant.collection_prefix' => 'recruitment_',
            'ai.ollama.vector_size' => 1024,
        ]);

        Http::fake([
            'https://qdrant.dongdongshop.store/collections/*' => function (Request $request) {
                if ($request->method() === 'GET') {
                    return Http::response([], 404);
                }

                return Http::response(['status' => 'ok'], 200);
            },
        ]);

        app(QdrantService::class)->ensureAllCollections();

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), 'qdrant.dongdongshop.store')
                && ! $request->hasHeader('api-key');
        });
    }
}
