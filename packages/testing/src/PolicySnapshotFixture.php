<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;

/**
 * Test infrastructure (C4.2-X1): the platform owns the settings; a service reads them from its local policy snapshot
 * (Edufy\Outbox\ReadsPolicySnapshot). Tests seed that snapshot with the owner's catalog defaults of the keys the service
 * reads, instead of running the platform seeders (SetScopeLevelsSeeder/SetDefinitionsSeeder/DatabaseSeeder).
 */
final class PolicySnapshotFixture
{
    public const FRESH_SECONDS = 10 * 366 * 86_400;

    /** @param array<string, mixed> $values */
    public static function platform(array $values): void
    {
        self::remember(TenantKey::platform(), $values);
    }

    /**
     * Effective policy as seen from one school (with no school override the school snapshot carries the platform values).
     *
     * @param  array<string, mixed>  $values
     */
    public static function school(string $schoolId, array $values): void
    {
        self::remember(new TenantKey('school', $schoolId), $values);
    }

    /** @param array<string, mixed> $values */
    private static function remember(TenantKey $key, array $values): void
    {
        app(TenantContext::class)->runFor($key, fn () => app(PolicySnapshot::class)->remember($key->type, $key->id, 1, $values, [], self::FRESH_SECONDS));
    }
}
