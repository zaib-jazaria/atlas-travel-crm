<?php

return [
    'enabled' => (bool) env('ATLAS_AI_ENABLED', false),
    'provider' => env('ATLAS_AI_PROVIDER', 'gemini'),
    'model' => env('ATLAS_AI_MODEL', 'gemini-3.1-flash-lite'),
    'api_key' => env('ATLAS_AI_API_KEY'),
    'timeout_seconds' => max(5, min(60, (int) env('ATLAS_AI_TIMEOUT_SECONDS', 30))),
    'monthly_text_budget_myr' => (float) env('ATLAS_AI_MONTHLY_TEXT_BUDGET_MYR', 0),
    'queue_connection' => env('ATLAS_AI_QUEUE_CONNECTION', 'atlas_assistant'),
    'queue' => 'atlas-assistant',
    'max_message_characters' => 4000,
    'max_attachment_kilobytes' => 8192,
    'proposal_expiry_minutes' => 30,
    'system_instruction_version' => 'atlas-assistant-v1',
    'gemini' => [
        'endpoint' => 'https://generativelanguage.googleapis.com/v1beta/models/',
        'input_usd_per_million_tokens' => (float) env('ATLAS_AI_INPUT_USD_PER_MILLION', 0.25),
        'output_usd_per_million_tokens' => (float) env('ATLAS_AI_OUTPUT_USD_PER_MILLION', 1.50),
        'usd_myr_rate' => (float) env('ATLAS_AI_USD_MYR_RATE', 5),
        'budget_buffer_percent' => max(0, (int) env('ATLAS_AI_BUDGET_BUFFER_PERCENT', 20)),
    ],
];
