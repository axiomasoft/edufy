<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Ledger;

use Billing\Domain\Models\CreditAccount;
use Billing\Infrastructure\Composition\OwnerAdmission;

/**
 * P9.2 / P0.5: сериализация проводок счёта через SELECT … FOR UPDATE строки bil_credit_accounts.
 * Дополняется структурным UNIQUE(account_id, prev_entry_id) на bil_credit_entries.
 */
final readonly class AccountRowLock
{
    public function lock(string $accountId): CreditAccount
    {
        OwnerAdmission::require('commerce.infrastructure.ledger.accountrowlock.lock');

        return CreditAccount::query()->whereKey($accountId)->lockForUpdate()->firstOrFail();
    }
}
