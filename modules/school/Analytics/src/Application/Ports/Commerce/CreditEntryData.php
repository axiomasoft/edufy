<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

use DateTimeImmutable;

/** Local consumer copy of Billing/Contracts/CreditEntryData (owner: commerce); disposition pending:C4.1 (A2.5). */
final readonly class CreditEntryData
{
    /**
     * @param  numeric-string  $delta
     * @param  numeric-string  $balanceAfter
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $prevEntryId,
        public int $seq,
        public string $delta,
        public string $balanceAfter,
        public CreditEntryType $entryType,
        public DateTimeImmutable $createdAt,
        public ?string $referenceType = null,
        public ?string $referenceId = null,
    ) {}
}
