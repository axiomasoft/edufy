<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;

/**
 * C4.1: Platform owns the settings; the ledger consume path (capture) reads the platform-scope policy snapshot from the
 * local carrier_policy_snapshot. Reservation tests seed it with the platform catalog defaults of the billing keys
 * (modules/platform/Platform/config/settings.php) instead of the platform seeders; Marketplace (same service) reuses it.
 */
final class BillingPolicy
{
    private const FRESH_SECONDS = 10 * 366 * 86_400;

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        'billing.grant_rollover' => 'none',
        'billing.purchased_expiry_months' => 0,
        'billing.overdraft_buffer_credits' => '0',
        'billing.plan_change_grant_mode' => 'upgrade_immediate_delta',
        'billing.burn_alert_thresholds' => [75, 90, 100],
        'billing.postpaid_invoicing' => false,
        'billing.overdue_policy' => 'block_topup',
        'billing.auto_topup_allowed' => true,
        'billing.ledger_write_max_retries' => 5,
        'billing.reservation_ttl_minutes' => 60,
        'billing.checkpoint_cadence_hours' => 24,
        'marketplace.adult_age_years' => 18,
    ];

    /** @param list<string> $without keys absent from the snapshot (fail-closed cases) */
    public static function forPlatform(array $without = []): void
    {
        $key = TenantKey::platform();
        $values = array_diff_key(self::DEFAULTS, array_flip($without));
        app(TenantContext::class)->runFor($key, fn () => app(PolicySnapshot::class)->remember($key->type, $key->id, 1, $values, [], self::FRESH_SECONDS));
    }

    /**
     * Effective platform policy as seen from one school (the platform owner resolves inheritance; with no school
     * override the school snapshot carries the platform values). $overrides models a school-level override.
     *
     * @param  array<string, mixed>  $overrides
     */
    public static function forSchool(string $schoolId, array $overrides = []): void
    {
        $key = new TenantKey('school', $schoolId);
        $values = array_replace(self::DEFAULTS, $overrides);
        app(TenantContext::class)->runFor($key, fn () => app(PolicySnapshot::class)->remember($key->type, $key->id, 1, $values, [], self::FRESH_SECONDS));
    }
}
