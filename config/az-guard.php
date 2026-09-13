<?php

declare(strict_types=1);

use AzGuard\Models\DirectGrant;
use AzGuard\Models\ModelHasScope;
use AzGuard\Models\Role;
use Identity\Infrastructure\Authorization\AdminPanelProvider;
use Identity\Infrastructure\Authorization\ApiPanelProvider;
use Identity\Infrastructure\Authorization\AppPanelProvider;

return [

    // Eloquent-модели AzGuard.
    'models' => [
        'role' => Role::class,
        'scope' => ModelHasScope::class,
        'direct_grant' => DirectGrant::class,
    ],

    // Модели аккаунтов принадлежат Identity.
    'models_namespace' => 'Identity\\Domain\\Models\\',

    'table_names' => [
        'roles' => 'roles',
        'model_has_roles' => 'model_has_roles',
        'model_has_scopes' => 'model_has_scopes',
        'role_permissions' => 'az_guard_role_permissions',
        'direct_grants' => 'az_direct_grants',
    ],

    // ВАЖНО: users (и доменные модели) в edufy — UUID, поэтому morph-колонки
    // model_has_roles/model_has_scopes/az_direct_grants должны быть uuid, а не int.
    'column_names' => [
        'morph_type' => env('AZ_GUARD_MORPH_TYPE', 'uuid'),
    ],

    // Школьная, платформенная и интеграционная панели; выбор панели явный.
    'panels' => [AppPanelProvider::class, AdminPanelProvider::class, ApiPanelProvider::class],

    'default_panel' => null,

    'middleware' => [
        'check_access_alias' => 'check.access',
        'register_middleware_in_appServiceProvider' => false,
    ],

    'cache' => [
        'store' => env('AZ_GUARD_CACHE_STORE', 'array'),
        'expiration_time' => 3600,
        'key' => 'azguard.permissions',
    ],

    'grant_sources' => [],

    'fail_on_source_exception' => true,

    'prune_expired_daily' => false,

    'features' => [
        // Платформенный админ не получает wildcard школьных прав.
        'wildcard_permission' => false,
        'teams' => false,
        'audit_log' => false,
        'direct_grants' => true,
    ],

    'teams' => [
        'foreign_key' => 'team_id',
    ],

];
