<?php

declare(strict_types=1);

namespace Billing\Application\Alerts;

use Billing\Domain\Events\CreditBalanceLow;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Support\Facades\Cache;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Support\ModelSnapshot;

final readonly class LowBalanceAlerts
{
    public function __construct(
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /** @param numeric-string $balanceAfter */
    public function evaluate(string $accountId, string $balanceAfter): void
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.application.alerts.lowbalancealerts.evaluate');
        $account = CreditAccount::query()->find($accountId);
        if ($account === null) {
            return;
        }

        if ($account->low_balance_threshold === null) {
            Cache::forget($this->cacheKey(accountId: $accountId));

            return;
        }
        $threshold = ModelSnapshot::numericFromScalar($account->low_balance_threshold);

        $cacheKey = $this->cacheKey(accountId: $accountId);

        if (bccomp($balanceAfter, $threshold, 4) >= 0) {
            Cache::forget($cacheKey);

            return;
        }

        if (Cache::has($cacheKey)) {
            return;
        }

        Cache::forever($cacheKey, true);

        \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new CreditBalanceLow(
            tenant: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Billing\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: [
                'account_id' => $accountId,
                'balance_after' => (float) $balanceAfter,
                'threshold' => (float) $threshold,
            ],
        ));
    }

    private function cacheKey(string $accountId): string
    {
        return "billing.low_balance.{$accountId}";
    }
}
