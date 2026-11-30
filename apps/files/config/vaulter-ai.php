<?php

declare(strict_types=1);

use Files\Infrastructure\Vaulter\Gating\RequireTenantVaulterFeatureMiddleware;

$gate = RequireTenantVaulterFeatureMiddleware::class.':vaulter.ai.documents,vaulter.ai.sheets';

return [
    'database' => [
        'connection' => env('VAULTER_AI_DB_CONNECTION', env('VAULTER_DB_CONNECTION', config('database.default'))),
        'table_prefix' => 'v_',
        'auto_load_routes' => (bool) env('VAULTER_AI_AUTO_LOAD_ROUTES', true),
    ],
    'route_prefix' => env('VAULTER_AI_ROUTE_PREFIX', 'api/vaulter-ai/v1'),
    'middleware' => ['api', $gate],
    'workspace_prefix' => env('VAULTER_AI_WORKSPACE_PREFIX', 'office'),
    'workspace_middleware' => ['web', $gate],
    'default_profile' => env('VAULTER_AI_DEFAULT_PROFILE', 'documents'),
    'profiles' => [
        'documents' => [
            'executor' => 'edufy-controllm',
            'provider_connection' => 'office_model',
            'commands' => ['text.replace_exact@1', 'text.insert_block@1', 'text.delete_block@1'],
            'approval' => 'human',
        ],
        'sheets' => [
            'executor' => 'edufy-controllm',
            'provider_connection' => 'office_model',
            'commands' => ['sheet.fill_formula@1'],
            'approval' => 'human',
        ],
    ],
    'limits' => [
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
    ],
    'rate_card' => [
        'issuer_id' => env('VAULTER_AI_RATE_CARD_ISSUER'),
        'key_id' => env('VAULTER_AI_RATE_CARD_KEY_ID'),
        'currency' => env('VAULTER_AI_RATE_CARD_CURRENCY', 'USD'),
        'credit_scale' => (int) env('VAULTER_AI_RATE_CARD_CREDIT_SCALE', 6),
        'snapshot_file' => env('VAULTER_AI_RATE_CARD_FILE'),
        'issuer_public_key' => env('VAULTER_AI_RATE_CARD_PUBLIC_KEY'),
    ],
    'secret_store' => ['connections' => []],
];
