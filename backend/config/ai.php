<?php

return [
    'enabled' => filter_var(env('AI_ENABLED', true), FILTER_VALIDATE_BOOL),

    // sync: đồng bộ ngay khi tạo/sửa; queue: đẩy qua hàng đợi Laravel
    'sync_mode' => env('AI_SYNC_MODE', 'sync'),

    'min_similarity' => (float) env('AI_MIN_SIMILARITY', 0.45),

    'min_job_match_score' => (float) env('AI_MIN_JOB_MATCH_SCORE', 60.0),

    'recommendation_refresh_minutes' => max(1, (int) env('AI_RECOMMENDATION_REFRESH_MINUTES', 3)),

    'job_recommendations_limit' => max(1, (int) env('AI_JOB_RECOMMENDATIONS_LIMIT', 20)),

    'candidate_recommendations_limit' => max(1, (int) env('AI_CANDIDATE_RECOMMENDATIONS_LIMIT', 60)),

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
