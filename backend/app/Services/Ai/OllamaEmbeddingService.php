<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class OllamaEmbeddingService
{
    /**
     * @return array<int, float>
     */
    public function embed(string $text): array
    {
        $vectors = $this->embedBatch([$text]);

        return $vectors[0];
    }

    /**
     * @param  array<int, string>  $texts
     * @return array<int, array<int, float>>
     */
    public function embedBatch(array $texts): array
    {
        $inputs = array_values(array_map(fn (string $text) => trim($text), $texts));
        if ($inputs === []) {
            return [];
        }

        $baseUrl = rtrim((string) config('ai.ollama.base_url'), '/');
        $model = (string) config('ai.ollama.embed_model', 'bge-m3');
        $expectedSize = (int) config('ai.ollama.vector_size', 1024);

        $response = Http::connectTimeout((int) config('ai.ollama.connect_timeout', 3))
            ->timeout((int) config('ai.ollama.timeout', 20))
            ->acceptJson()
            ->post("{$baseUrl}/api/embed", [
                'model' => $model,
                'input' => count($inputs) === 1 ? $inputs[0] : $inputs,
            ]);

        if (! $response->successful()) {
            throw new RuntimeException("Ollama embed failed with HTTP {$response->status()}: {$response->body()}");
        }

        $embeddings = $response->json('embeddings');
        if (! is_array($embeddings) || count($embeddings) !== count($inputs)) {
            throw new RuntimeException('Ollama embed response has missing or mismatched embeddings count.');
        }

        return array_map(function ($vector) use ($expectedSize): array {
            if (! is_array($vector) || ($expectedSize > 0 && count($vector) !== $expectedSize)) {
                $actual = is_array($vector) ? count($vector) : 0;
                throw new RuntimeException("Unexpected embedding vector dimension: expected {$expectedSize}, got {$actual}.");
            }

            return array_map(fn ($value) => (float) $value, $vector);
        }, $embeddings);
    }

    /**
     * @return array{ok: bool, model: string, dimensions: int, error: ?string}
     */
    public function healthCheck(): array
    {
        $model = (string) config('ai.ollama.embed_model', 'bge-m3');

        try {
            $vector = $this->embed('Xin chào, đây là bài kiểm tra embedding.');

            return [
                'ok' => true,
                'model' => $model,
                'dimensions' => count($vector),
                'error' => null,
            ];
        } catch (\Throwable $exception) {
            return [
                'ok' => false,
                'model' => $model,
                'dimensions' => 0,
                'error' => $exception->getMessage(),
            ];
        }
    }
}
