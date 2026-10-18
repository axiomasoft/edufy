<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

use DateTimeInterface;

/** Local consumer copy of Billing/Contracts/CreditLedgerQuery (owner: commerce); current owner read. */
interface CreditLedgerQuery
{
    /** @return iterable<CreditEntryData> */
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable;
}
