<?php

return [
    'platform_owner' => [
        'database' => env('ATLAS_PLATFORM_OWNER_DATABASE'),
        'name' => env('ATLAS_PLATFORM_OWNER_NAME'),
        'email' => env('ATLAS_PLATFORM_OWNER_EMAIL'),
        'password' => env('ATLAS_PLATFORM_OWNER_PASSWORD'),
    ],
    'legacy_upload_dir' => env('ATLAS_LEGACY_UPLOAD_DIR', '/var/lib/vibe/uploads'),
    'public_url' => rtrim((string) env('ATLAS_PUBLIC_URL', env('APP_URL', 'http://localhost')), '/'),
    'whatsapp' => [
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN', env('WHATSAPP_VERIFY_TOKEN')),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION'),
        'quote_template' => env('WHATSAPP_QUOTE_TEMPLATE'),
        'quote_template_language' => env('WHATSAPP_QUOTE_TEMPLATE_LANGUAGE', 'en'),
    ],
];
