<?php

declare(strict_types=1);

return [
    'default_tenant_id' => env('VAULTER_AI_SHEETS_DEFAULT_TENANT_ID', env('VAULTER_AI_DOCUMENTS_DEFAULT_TENANT_ID')),
    'default_project_scope' => env('VAULTER_AI_SHEETS_DEFAULT_PROJECT_SCOPE', env('VAULTER_AI_DOCUMENTS_DEFAULT_PROJECT_SCOPE', 'default')),
    'range_read' => [
        'enabled' => (bool) env('VAULTER_AI_SHEETS_RANGE_READ_ENABLED', false),
        'max_cells' => 100,
    ],
];
