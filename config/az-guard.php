<?php

declare(strict_types=1);

use App\Guards\AppPanelProvider;
use AzGuard\Models\DirectGrant;
use AzGuard\Models\ModelHasScope;
use AzGuard\Models\Role;

return [

    // Eloquent-модели AzGuard.
    'models' => [
        'role' => Role::class,
        'scope' => ModelHasScope::class,
        'direct_grant' => DirectGrant::class,
    ],

    'models_namespace' => 'App\\Models\\',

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

    // Панели AzGuard (группировка прав). Пока одна — app (ученик/учитель/родитель).
    // Админ/министерство панели добавим вместе с Filament-UI отдельной задачей.
    'panels' => [
        AppPanelProvider::class,
    ],

    'default_panel' => 'app',

    'middleware' => [
        'check_access_alias' => 'check.access',
        'register_middleware_in_appServiceProvider' => false,
    ],

    'cache' => [
        'store' => env('AZ_GUARD_CACHE_STORE', 'array'),
        'expiration_time' => 3600,
        'key' => 'azguard.permissions',
    ],

    'grant_sources' => null,

    'fail_on_source_exception' => false,

    'prune_expired_daily' => false,

    'features' => [
        // Разрешаем wildcard '*' — нужен для super_admin (полный доступ).
        'wildcard_permission' => true,
        'teams' => false,
        'audit_log' => false,
        'direct_grants' => true,
    ],

    'teams' => [
        'foreign_key' => 'team_id',
    ],

];
