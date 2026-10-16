<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use DateTimeInterface;

/** Read-only consumer projection of Commerce activity; legacy repair selectors are retired. */
interface CreditLedgerQuery
{
    /** @return iterable<CreditEntryData> Bounded Commerce pages, iterated in the consumer. */
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable;
}
