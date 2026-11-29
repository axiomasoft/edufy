<?php

declare(strict_types=1);

/**
 * Эталон конфигурации SocKit в apps/community/config/sockit.php (P8.3–P8.4).
 *
 * КРИТИЧНО (проверено по SocKit\Schema\Internal\StorageDeployment & StorageEndpoint):
 * - Каждый элемент `storage.deployments.<conn>` допускает ТОЛЬКО ключи ['cluster', 'endpoint', 'aliases'].
 * - `endpoint` и каждый элемент `aliases` ОБЯЗАНЫ быть массивом ['host' => string, 'port' => int].
 * - Схема `community` задаётся в панели (`sockit:make-panel ... --connection=community --schema=community`) и в DB connection search_path,
 *   а НЕ ключом `schema` внутри `storage.deployments`.
 * - Регистрация deployment `'community'` обязательна для совпадения с `--connection=community` в канонической команде
 *   `sockit:make-panel` (Audit B3 #18); `'pgsql'` разделяет тот же `cluster` и `endpoint` (согласовано с `StorageDeployment::assertConsistent()`).
 * - Глобальный `privacy.floor` задаёт жёсткий нижний предел (`direct`); все 7 поверхностей Edufy регистрируются
 *   валидными dotted `SurfaceKindId` (`edufy.tenant-default`, `edufy.class-community`, `edufy.school-community`,
 *   `edufy.club`, `edufy.subject`, `edufy.school-public`, `edufy.platform-announcements`) и отображаются через
 *   `EdufySurfaceKindMap::TO_PRIVACY_FLOOR` на соответствующие ключи (`tenant_default`, `class_community`,
 *   `school_community`, `club`, `subject`, `school_public`, `platform_announcements`) с точными лимитами
 *   (включая `minor_max_scope: direct|group|contour`) из `modules/community/Social/config/social.php` (Audit B4 #2).
 */
return [
    'storage' => [
        'deployments' => [
            'community' => [
                'cluster' => env('SOCKIT_PG_CLUSTER', 'edufy-pg19'),
                'endpoint' => [
                    'host' => env('DB_HOST', 'pgsql'),
                    'port' => (int) env('DB_PORT', 5432),
                ],
                'aliases' => [],
            ],
            'pgsql' => [
                'cluster' => env('SOCKIT_PG_CLUSTER', 'edufy-pg19'),
                'endpoint' => [
                    'host' => env('DB_HOST', 'pgsql'),
                    'port' => (int) env('DB_PORT', 5432),
                ],
                'aliases' => [],
            ],
        ],
    ],

    'events' => [
        'source_generation' => (string) env('SOCKIT_EVENTS_SOURCE_GENERATION', '1'),
        'lease_seconds' => 30,
        'retry_seconds' => 5,
        'max_attempts' => 10,
    ],

    'ids' => [
        'strategy' => 'uuid7',
    ],

    'panels' => [
        \Social\Infrastructure\SocKit\Panels\EdufySocialPanelProvider::class,
    ],

    'surfaces' => [
        \Social\Infrastructure\SocKit\Surfaces\EdufySocialSurfaceProvider::class,
    ],

    'modules' => [
        'enabled' => [
            'sockit.posts',
            'sockit.reactions',
            'sockit.groups',
        ],
        'settings' => [
            'sockit.posts' => [
                'max_body_bytes' => 65536,
            ],
        ],
    ],

    'resolvers' => [
        'tenant' => \Social\Infrastructure\SocKit\EdufySocKitTenantResolver::class,
        'actor' => \Social\Infrastructure\SocKit\EdufySocKitActorResolver::class,
        'contour' => \Social\Infrastructure\SocKit\EdufySocKitContourResolver::class,
        'audience' => \Social\Infrastructure\SocKit\EdufySocKitAudienceResolver::class,
        // Конкретный базовый авторизатор (EdufySocKitRoleAuthorizer) регистрируется отдельным binding в SocialServiceProvider,
        // а здесь подключён декоратор TariffGatedActionAuthorizer (Audit B #43, B2 #52, B3 #2 — без циклической DI-зависимости!).
        'authorizer' => \Social\Infrastructure\SocKit\TariffGatedActionAuthorizer::class,
        'groups' => \Social\Infrastructure\SocKit\EdufySocKitGroupMembership::class,
        'surface_policy' => \Social\Infrastructure\SocKit\EdufySocKitAudiencePolicy::class,
        'targets' => \Social\Infrastructure\SocKit\EdufySocKitTargetResolver::class,
    ],

    // Fail-closed базовый PrivacyFloor; никогда не расширяется платными тарифами Tariffler (S17).
    'privacy' => [
        'floor' => [
            'allowed_scopes' => ['direct', 'group', 'contour', 'platform', 'public'],
            'default_scope' => 'contour',
            'max_scope' => 'public',
            'minor_default_scope' => 'direct',
            'minor_max_scope' => 'contour',
            'contour_levels' => ['class', 'school'],
        ],
    ],
];
