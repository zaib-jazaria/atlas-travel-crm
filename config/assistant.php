<?php

return [
    'enabled' => (bool) env('ATLAS_AI_ENABLED', true) && (bool) env('OPENAI_API_KEY'),
    'engine' => env('ATLAS_AI_ENGINE', 'laravel_ai'),
    'catalogue_version' => 'myatlas-travel-hr-2026-10-v1',
    'provider' => env('ATLAS_AI_PROVIDER', 'openai'),
    'model' => env('ATLAS_AI_MODEL', 'gpt-6-luna'),
    // Four bounded agent steps must remain below the existing 55-second queue timeout.
    'timeout_seconds' => max(5, min(12, (int) env('ATLAS_AI_TIMEOUT_SECONDS', 10))),
    'tls_ca_bundle' => env('ATLAS_AI_CA_BUNDLE') ?: true,
    'monthly_text_budget_myr' => (float) env('ATLAS_AI_MONTHLY_TEXT_BUDGET_MYR', 30),
    'queue_connection' => env('ATLAS_AI_QUEUE_CONNECTION', 'atlas_assistant'),
    'queue' => 'atlas-assistant',
    'max_message_characters' => 4000,
    'max_attachment_kilobytes' => 8192,
    'proposal_expiry_minutes' => 30,
    'system_instruction_version' => 'atlas-assistant-openai-v1',
    'openai' => [
        'endpoint' => 'https://api.openai.com/v1/responses',
        'input_usd_per_million_tokens' => (float) env('ATLAS_AI_INPUT_USD_PER_MILLION', 0.10),
        'cached_input_usd_per_million_tokens' => (float) env('ATLAS_AI_CACHED_INPUT_USD_PER_MILLION', 0.01),
        'output_usd_per_million_tokens' => (float) env('ATLAS_AI_OUTPUT_USD_PER_MILLION', 0.50),
        'usd_myr_rate' => (float) env('ATLAS_AI_USD_MYR_RATE', 5),
        'budget_buffer_percent' => max(0, (int) env('ATLAS_AI_BUDGET_BUFFER_PERCENT', 20)),
    ],
    'decisions' => [
        'enabled' => (bool) env('ATLAS_AI_DECISIONS_ENABLED', true),
        'endpoint' => 'https://api.openai.com/v1/decisions',
        'model' => 'gpt-6-luna',
        'timeout_seconds' => max(5, min(20, (int) env('ATLAS_AI_DECISIONS_TIMEOUT_SECONDS', 10))),
        'off_topic_confidence' => max(0.90, min(1, (float) env('ATLAS_AI_OFF_TOPIC_CONFIDENCE', 0.95))),
    ],
];
