<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;

/**
 * C4.1: Platform owns the settings; the ledger consume path (capture) reads the platform-scope policy snapshot from the
 * local carrier_policy_snapshot. Reservation tests seed it with the platform catalog defaults of the billing keys
 * (modules/platform/Platform/config/settings.php) instead of the platform seeders.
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
    ];

    public static function forPlatform(): void
    {
        $key = TenantKey::platform();
        app(TenantContext::class)->runFor($key, fn () => app(PolicySnapshot::class)->remember($key->type, $key->id, 1, self::DEFAULTS, [], self::FRESH_SECONDS));
    }
}
