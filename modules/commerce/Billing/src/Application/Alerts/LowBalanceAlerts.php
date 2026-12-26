<?php

declare(strict_types=1);

namespace Billing\Application\Alerts;

use Billing\Domain\Events\CreditBalanceLow;
use Billing\Domain\Models\CreditAccount;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Support\ModelSnapshot;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use Illuminate\Support\Facades\Cache;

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
        RuntimeOwnerAdmission::requireFor('commerce.application.alerts.lowbalancealerts.evaluate', 'commerce');
        $account = CreditAccount::query()->find($accountId);
        if ($account === null) {
            return;
        }

        $cache = Cache::store('central');
        if ($account->low_balance_threshold === null) {
            $cache->forget($this->cacheKey(accountId: $accountId));

            return;
        }
        $threshold = ModelSnapshot::numericFromScalar($account->low_balance_threshold);

        $cacheKey = $this->cacheKey(accountId: $accountId);

        if (bccomp($balanceAfter, $threshold, 4) >= 0) {
            $cache->forget($cacheKey);

            return;
        }

        if ($cache->has($cacheKey)) {
            return;
        }

        $cache->forever($cacheKey, true);

        RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class)->publish(new CreditBalanceLow(
            tenant: RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class),
            registry: RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class),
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
