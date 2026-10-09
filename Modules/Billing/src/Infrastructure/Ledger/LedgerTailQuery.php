<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Ledger;

use Billing\Domain\Models\CreditEntry;

final readonly class LedgerTailQuery implements LedgerTailLocator
{
    public function tail(string $accountId): ?CreditEntry
    {
        \Billing\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.ledger.ledgertailquery.tail');
        return CreditEntry::query()
            ->where('account_id', $accountId)
            ->orderByDesc('seq')
            ->first();
    }
}
