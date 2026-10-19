<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Ledger;

use Billing\Domain\Models\CreditEntry;

/**
 * Canonical tail of an account chain: the unique walk of prev_entry_id,
 * stored as seq (not created_at, not UUID id).
 */
interface LedgerTailLocator
{
    public function tail(string $accountId): ?CreditEntry;
}
