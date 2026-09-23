<?php

declare(strict_types=1);

namespace Billing\Application\Alerts;

use Billing\Domain\Events\CreditBalanceLow;
use Billing\Domain\Models\CreditAccount;
use Illuminate\Support\Facades\Cache;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\ModelSnapshot;

final readonly class LowBalanceAlerts
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /** @param numeric-string $balanceAfter */
    public function evaluate(string $accountId, string $balanceAfter): void
    {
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

        $this->events->publish(new CreditBalanceLow(
            tenant: $this->tenant,
            registry: $this->registry,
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
