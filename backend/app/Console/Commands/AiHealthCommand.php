<?php

namespace App\Console\Commands;

use App\Services\Ai\OllamaEmbeddingService;
use App\Services\Ai\QdrantService;
use Illuminate\Console\Command;

class AiHealthCommand extends Command
{
    protected $signature = 'ai:health';

    protected $description = 'Kiểm tra kết nối Ollama embedding và Qdrant vector database';

    public function handle(OllamaEmbeddingService $ollama, QdrantService $qdrant): int
    {
        $this->info('Kiểm tra cấu hình AI...');
        $this->line('AI_ENABLED: '.(config('ai.enabled') ? 'true' : 'false'));
        $this->line('OLLAMA_BASE_URL: '.config('ai.ollama.base_url'));
        $this->line('QDRANT_URL: '.config('ai.qdrant.url'));

        $ollamaResult = $ollama->healthCheck();
        if ($ollamaResult['ok']) {
            $this->info("Ollama ({$ollamaResult['model']}): OK ({$ollamaResult['dimensions']} dimensions)");
        } else {
            $this->error("Ollama ({$ollamaResult['model']}): FAILED - {$ollamaResult['error']}");
        }

        $qdrantResult = $qdrant->healthCheck();
        if ($qdrantResult['ok']) {
            $this->info('Qdrant: OK (collections: '.(count($qdrantResult['collections']) > 0 ? implode(', ', $qdrantResult['collections']) : 'none').')');

            foreach ([$qdrant->jobsCollection(), $qdrant->candidatesCollection()] as $collection) {
                $stats = $qdrant->collectionStats($collection);
                if ($stats['exists']) {
                    $this->line("  - {$collection}: {$stats['points_count']} points");
                } else {
                    $this->warn("  - {$collection}: chưa được tạo (chạy php artisan ai:qdrant-init)");
                }
            }
        } else {
            $this->error('Qdrant: FAILED - '.$qdrantResult['error']);
        }

        return ($ollamaResult['ok'] && $qdrantResult['ok']) ? self::SUCCESS : self::FAILURE;
    }
}
