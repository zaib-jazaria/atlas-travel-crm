<?php

return [
    'legacy_upload_dir' => env('ATLAS_LEGACY_UPLOAD_DIR', '/var/lib/vibe/uploads'),
    'whatsapp' => [
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
        'access_token' => env('WHATSAPP_ACCESS_TOKEN'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v22.0'),
    ],
];
