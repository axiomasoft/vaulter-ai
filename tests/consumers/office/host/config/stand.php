<?php

declare(strict_types=1);

return [
    'profile' => env('STAND_PROFILE', 'ai-text'),
    'executor' => env('STAND_EXECUTOR', env('STAND_PROFILE', 'ai-text') === 'ai-agentools' ? 'agentools' : 'laravel-ai'),
    'has_sheets' => (bool) env('STAND_HAS_SHEETS', env('STAND_PROFILE', 'ai-text') === 'ai-sheets'),
    'has_collaboration' => (bool) env('STAND_HAS_COLLABORATION', in_array(env('STAND_PROFILE', 'ai-text'), ['ai-collaboration', 'ai-collaboration-live', 'ai-pilot-review-live'], true)),
    'has_documents' => (bool) env('STAND_HAS_DOCUMENTS', true),
    'review_manifest_public_key' => env('OFFICE_REVIEW_MANIFEST_PUBLIC_KEY'),
    'run_id' => env('STAND_RUN_ID', ''),
    'settle_ipc' => env('STAND_SETTLE_IPC', ''),
    'fixture_token' => env('FIXTURE_TOKEN', ''),
    'collaboration_jwt_keys' => env('VAULTER_COLLAB_JWT_KEYS'),
    'collaboration_webhook_secret' => env('VAULTER_COLLAB_WEBHOOK_SECRET'),
    'approval' => env('VAULTER_AI_STAND_APPROVAL', env('STAND_APPROVAL', 'automatic')),
    'deterministic_script' => (bool) env('VAULTER_AI_DETERMINISTIC_SCRIPT', true),
];
