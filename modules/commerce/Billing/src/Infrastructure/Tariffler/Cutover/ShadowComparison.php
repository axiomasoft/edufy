<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Tariffler\Cutover;

use Tariffler\Quotas\Storage\QuotaStore;

final readonly class ShadowComparison
{
    public function __construct(private OperationOwnerRouter $router, private EntitlementBridge $bridge) {}

    public function compare(string $accountRef): array
    {
        return CutoverJournal::atomic(function ($db) use ($accountRef) {
            $account = $this->router->account($accountRef, true);
            [, $pools] = $this->bridge->funding($this->router->holder($account));
            $rows = $db->table('trf_pool_balances')->where('space_id', config('tariffler.space_id'))
                ->whereIn('pool_id', $pools)->orderBy('pool_id')->sharedLock()->get();
            $available = '0';
            foreach ($rows as $row) {
                $available = bcadd($available, QuotaStore::free($row), 0);
            }
            $legacy = bcmul((string) $account->balance, '10000', 0);

            return ['account_ref' => $account->id, 'legacy_minor' => $legacy, 'tariffler_minor' => $available,
                'difference_minor' => bcsub($legacy, $available, 0)];
        });
    }
}
