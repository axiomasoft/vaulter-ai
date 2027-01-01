<?php

declare(strict_types=1);

return [
    'database' => [
        'connection' => env('VAULTER_AI_DB_CONNECTION'),
        'table_prefix' => env('VAULTER_AI_TABLE_PREFIX', 'v_'),
        'auto_load_routes' => (bool) env('VAULTER_AI_AUTO_LOAD_ROUTES', true),
    ],
    'route_prefix' => env('VAULTER_AI_ROUTE_PREFIX', 'api/vaulter-ai/v1'),
    'middleware' => ['api'],
    'workspace_prefix' => env('VAULTER_AI_WORKSPACE_PREFIX', 'office'),
    'workspace_middleware' => ['web'],
    'approved_command_queue' => env('VAULTER_AI_APPROVED_COMMAND_QUEUE', 'office-agent'),
    'default_profile' => env('VAULTER_AI_DEFAULT_PROFILE', 'documents'),
    'retention' => [
        'run_context_seconds' => 604800,
        'run_ledger_seconds' => 7776000,
    ],
    'profiles' => [
        // Use 'published' only with a host PublishedRevisionPolicy and a PublicationDirectory.
        // Validate the effective bindings with php artisan office:check-publications.
        'documents' => [
            'publication' => 'workspace',
            'executor' => 'laravel-ai',
            'provider_connection' => 'office_model',
            'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'],
            'approval' => 'human',
        ],
        'sheets' => [
            'executor' => 'laravel-ai',
            'provider_connection' => 'office_model',
            'commands' => ['sheet.fill_formula@1', 'sheet.fill_formula@2'],
            'approval' => 'human',
        ],
        'office-pilot' => [
            'executor' => 'agentools',
            'provider_connection' => 'office_model',
            'commands' => ['text.replace_exact@1', 'sheet.fill_formula@2'],
            'approval' => 'human',
            'require_host_revision' => true,
            // Optional for other profiles. Apply AI migration 000711 before enabling these.
            'max_run_steps' => 32,
            'max_run_reads' => 20,
            'max_run_seconds' => 3600,
            'run_context_ttl_seconds' => 86400,
        ],
    ],
    'limits' => [
        'max_dispatch_attempts' => 5,
        'search_default_limit' => 5,
        'search_max_limit' => 50,
        'search_max_candidates' => 500,
        'read_default_limit' => 20,
        'read_max_rows' => 20,
        'read_max_bytes' => 16384,
        'prepare_max_targets' => 20,
        'read_token_ttl_seconds' => 900,
        'search_page_ttl_seconds' => 900,
        'proposal_ttl_seconds' => 3600,
    ],
    'encryption' => [
        'key_id' => env('VAULTER_AI_KEY_ID', 'app-key-v1'),
        // Master keys by payload key ID. Unmapped IDs use APP_KEY.
        'keys' => [],
    ],
    'secret_store' => [
        'default_model' => env('VAULTER_AI_MODEL'),
        // Versions above 1 require an explicit master key in keys.
        'key_version' => (int) env('VAULTER_AI_SECRET_KEY_VERSION', 1),
        'keys' => [],
        'connections' => [
            'office_model' => [
                'driver' => env('VAULTER_AI_PROVIDER', 'openai'),
                'key' => env('VAULTER_AI_PROVIDER_KEY', env('OPENAI_API_KEY')),
                'model' => env('VAULTER_AI_MODEL'),
                'url' => env('VAULTER_AI_PROVIDER_URL', env('OPENAI_BASE_URL')),
            ],
        ],
    ],
    'chat' => [
        'max_generation_attempts' => 5,
        'max_tool_calls' => 32,
        'max_output_bytes' => 65536,
        'max_body_bytes' => 1_048_576,
        'max_retries' => 2,
        'retry_backoff_ms' => 100,
        'request_timeout_seconds' => 30,
        'wakeup_transport' => env('VAULTER_AI_WAKEUP_TRANSPORT'),
        'wakeup' => [
            'redis_connection' => env('VAULTER_AI_WAKEUP_REDIS_CONNECTION'),
            'stream_prefix' => env('VAULTER_AI_WAKEUP_STREAM_PREFIX', 'vaulter:ai:wakeup:'),
            'stream_maxlen' => (int) env('VAULTER_AI_WAKEUP_STREAM_MAXLEN', 1000),
            'stream_ttl_seconds' => (int) env('VAULTER_AI_WAKEUP_STREAM_TTL_SECONDS', 3600),
        ],
    ],
];
