<?php

declare(strict_types=1);

namespace Billing\Application\Ledger;

use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;

final readonly class ComputeBalanceAfter
{
    /**
     * @param  numeric-string  $delta
     * @return numeric-string
     */
    public function execute(CreditAccount $account, ?CreditEntry $tail, string $delta): string
    {
        $prior = $tail === null ? $account->balance : $tail->balance_after;

        return bcadd($prior, $delta, 4);
    }
}
