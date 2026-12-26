<?php

declare(strict_types=1);
use Social\Infrastructure\SocKit\EdufySocKitActorResolver;
use Social\Infrastructure\SocKit\EdufySocKitAudiencePolicy;
use Social\Infrastructure\SocKit\EdufySocKitAudienceResolver;
use Social\Infrastructure\SocKit\EdufySocKitContourResolver;
use Social\Infrastructure\SocKit\EdufySocKitGroupMembership;
use Social\Infrastructure\SocKit\EdufySocKitRoleAuthorizer;
use Social\Infrastructure\SocKit\EdufySocKitTargetResolver;
use Social\Infrastructure\SocKit\EdufySocKitTenantResolver;
use Social\Infrastructure\SocKit\Panels\EdufySocialPanelProvider;
use Social\Infrastructure\SocKit\Surfaces\ClassCommunitySurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\ClubSurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\EdufySocialSurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\PlatformAnnouncementsSurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\SchoolCommunitySurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\SchoolPublicSurfaceProvider;
use Social\Infrastructure\SocKit\Surfaces\SubjectSurfaceProvider;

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
        EdufySocialPanelProvider::class,
    ],

    'surfaces' => [
        EdufySocialSurfaceProvider::class,
        ClassCommunitySurfaceProvider::class,
        SchoolCommunitySurfaceProvider::class,
        ClubSurfaceProvider::class,
        SubjectSurfaceProvider::class,
        SchoolPublicSurfaceProvider::class,
        PlatformAnnouncementsSurfaceProvider::class,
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
        'tenant' => EdufySocKitTenantResolver::class,
        'actor' => EdufySocKitActorResolver::class,
        'contour' => EdufySocKitContourResolver::class,
        'audience' => EdufySocKitAudienceResolver::class,
        'authorizer' => EdufySocKitRoleAuthorizer::class,
        'groups' => EdufySocKitGroupMembership::class,
        'surface_policy' => EdufySocKitAudiencePolicy::class,
        'targets' => EdufySocKitTargetResolver::class,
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
