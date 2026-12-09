<?php

declare(strict_types=1);

// The community connection inherits Laravel's pgsql endpoint, including its loopback default.
$host = (string) env('DB_HOST', '127.0.0.1');
$port = (int) env('DB_PORT', 5432);
$address = env('SOCKIT_PG_ADDRESS');
$aliases = [];
if (is_string($address) && $address !== '') {
    $aliases[] = ['host' => $address, 'port' => $port];
} elseif (! str_starts_with($host, '/') && ! filter_var($host, FILTER_VALIDATE_IP)) {
    // PostgreSQL reports the numeric server address even when Laravel connects through DNS.
    foreach (gethostbynamel($host) ?: [] as $resolved) {
        $aliases[] = ['host' => $resolved, 'port' => $port];
    }
}
$deployment = [
    'cluster' => env('SOCKIT_PG_CLUSTER', 'edufy-pg19'),
    'endpoint' => ['host' => $host, 'port' => $port],
    'aliases' => $aliases,
];

return [
    'storage' => ['deployments' => ['community' => $deployment, 'pgsql' => $deployment]],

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
        \Social\Infrastructure\SocKit\Surfaces\ClassCommunitySurfaceProvider::class,
        \Social\Infrastructure\SocKit\Surfaces\SchoolCommunitySurfaceProvider::class,
        \Social\Infrastructure\SocKit\Surfaces\ClubSurfaceProvider::class,
        \Social\Infrastructure\SocKit\Surfaces\SubjectSurfaceProvider::class,
        \Social\Infrastructure\SocKit\Surfaces\SchoolPublicSurfaceProvider::class,
        \Social\Infrastructure\SocKit\Surfaces\PlatformAnnouncementsSurfaceProvider::class,
    ],

    'modules' => [
        'enabled' => [
            'sockit.posts',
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
        'authorizer' => \Social\Infrastructure\SocKit\EdufySocKitRoleAuthorizer::class,
        'groups' => \Social\Infrastructure\SocKit\EdufySocKitGroupMembership::class,
        'surface_policy' => \Social\Infrastructure\SocKit\EdufySocKitAudiencePolicy::class,
        'targets' => \Social\Infrastructure\SocKit\EdufySocKitTargetResolver::class,
    ],

    'privacy' => [
        'floor' => [
            'allowed_scopes' => ['direct', 'group', 'contour', 'platform', 'public'],
            'default_scope' => 'public',
            'max_scope' => 'public',
            'minor_default_scope' => 'contour',
            'minor_max_scope' => 'contour',
            'contour_levels' => ['class', 'school'],
        ],
    ],
];
