<?php

return [
    'enabled' => (bool) env('AI_SQL_ENABLED', false),
    'schema' => env('AI_DB_SCHEMA', 'public'),
    'allowed_tables' => array_values(array_filter(array_map('trim', explode(',', (string) env('AI_DB_ALLOWED_TABLES', ''))))),
    'max_rows' => max(1, min(500, (int) env('AI_SQL_MAX_ROWS', 100))),
    'max_result_bytes' => max(1024, min(1048576, (int) env('AI_SQL_MAX_RESULT_BYTES', 131072))),
    'timeout_ms' => max(100, min(10000, (int) env('AI_SQL_TIMEOUT_MS', 3000))),
    'requests_per_minute' => max(1, min(30, (int) env('AI_SQL_REQUESTS_PER_MINUTE', 8))),
    'provision_host' => env('AI_DB_ACCOUNT_HOST', 'localhost'),
];
