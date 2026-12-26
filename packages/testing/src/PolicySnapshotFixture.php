<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Illuminate\Support\Facades\DB;

/**
 * Test infrastructure: the platform owns the settings; a service reads them from its local policy snapshot
 * (Edufy\Outbox\ReadsPolicySnapshot). Tests seed that snapshot with the owner's catalog defaults of the keys the service
 * reads, instead of running the platform seeders (SetScopeLevelsSeeder/SetDefinitionsSeeder/DatabaseSeeder).
 */
final class PolicySnapshotFixture
{
    public const int FRESH_SECONDS = 10 * 366 * 86_400;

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
        // Like the owner, a re-seed with different values is a new snapshot version: same-version answers must agree
        // (PolicySnapshot S2), so the fixture never reuses the stored version.
        app(TenantContext::class)->runFor($key, function () use ($key, $values): void {
            $stored = DB::table('carrier_policy_snapshot')->where('scope_type', $key->type)
                ->where(fn ($query) => $key->id === null ? $query->whereNull('scope_id') : $query->where('scope_id', $key->id))
                ->max('version');
            app(PolicySnapshot::class)->remember($key->type, $key->id, (int) $stored + 1, $values, [], self::FRESH_SECONDS);
        });
    }
}
