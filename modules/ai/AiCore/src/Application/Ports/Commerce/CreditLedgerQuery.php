<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use DateTimeInterface;

/** Local consumer copy of Billing/Contracts/CreditLedgerQuery (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
interface CreditLedgerQuery
{
    /** @return iterable<CreditEntryData> Bounded Commerce pages, iterated in the consumer. */
    public function entriesFor(string $accountId, ?DateTimeInterface $from = null, ?DateTimeInterface $to = null): iterable;

    public function consumeEntryId(string $referenceType, string $referenceId): ?string;

    /**
     * @param  callable(list<CreditEntryData>): void  $callback
     */
    public function chunkConsumeEntriesByReferenceType(string $referenceType, int $size, callable $callback): void;

    public function schoolHolderId(string $accountId): ?string;
}
