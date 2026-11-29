<?php

declare(strict_types=1);

return [
    'profile' => env('STAND_PROFILE', 'ai-text'),
    'review_manifest_public_key' => env('OFFICE_REVIEW_MANIFEST_PUBLIC_KEY'),
    'run_id' => env('STAND_RUN_ID', ''),
    'settle_ipc' => env('STAND_SETTLE_IPC', ''),
    'fixture_token' => env('FIXTURE_TOKEN', ''),
    'collaboration_jwt_keys' => env('VAULTER_COLLAB_JWT_KEYS'),
    'collaboration_webhook_secret' => env('VAULTER_COLLAB_WEBHOOK_SECRET'),
    'approval' => env('VAULTER_AI_STAND_APPROVAL', 'automatic'),
    'deterministic_script' => (bool) env('VAULTER_AI_DETERMINISTIC_SCRIPT', true),
];
