<?php

namespace App\Console\Commands;

use App\Services\Ai\QdrantService;
use Illuminate\Console\Command;

class AiQdrantInitCommand extends Command
{
    protected $signature = 'ai:qdrant-init';

    protected $description = 'Khởi tạo các collection và payload index trên Qdrant';

    public function handle(QdrantService $qdrant): int
    {
        $qdrant->ensureAllCollections();

        $this->info('Đã khởi tạo Qdrant collections và payload indexes thành công:');
        $this->line(' - '.$qdrant->jobsCollection());
        $this->line(' - '.$qdrant->candidatesCollection());

        return self::SUCCESS;
    }
}
