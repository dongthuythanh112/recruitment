<?php

return [
    'enabled' => filter_var(env('AI_ENABLED', true), FILTER_VALIDATE_BOOL),

    // sync: đồng bộ ngay khi tạo/sửa; queue: đẩy qua hàng đợi Laravel
    'sync_mode' => env('AI_SYNC_MODE', 'sync'),

    'min_similarity' => (float) env('AI_MIN_SIMILARITY', 0.45),

    'ollama' => [
        'base_url' => rtrim((string) env('OLLAMA_BASE_URL', 'http://localhost:11434'), '/'),
        'embed_model' => env('OLLAMA_EMBED_MODEL', 'bge-m3'),
        'vector_size' => (int) env('OLLAMA_VECTOR_SIZE', 1024),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 20),
        'connect_timeout' => (int) env('OLLAMA_CONNECT_TIMEOUT', 3),
    ],

    'qdrant' => [
        'url' => rtrim((string) env('QDRANT_URL', 'https://qdrant.dongdongshop.store'), '/'),
        'api_key' => env('QDRANT_API_KEY'),
        'collection_prefix' => env('QDRANT_COLLECTION_PREFIX', 'recruitment_'),
        'timeout' => (int) env('QDRANT_TIMEOUT', 10),
        'connect_timeout' => (int) env('QDRANT_CONNECT_TIMEOUT', 3),
    ],
];
