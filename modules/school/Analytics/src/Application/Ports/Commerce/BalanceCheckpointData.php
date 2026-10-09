<?php

declare(strict_types=1);

namespace Analytics\Application\Ports\Commerce;

use DateTimeImmutable;

/** Local consumer copy of Billing/Contracts/BalanceCheckpointData (owner: commerce); disposition pending:C4.1 (A2.5). */
final readonly class BalanceCheckpointData
{
    /** @param numeric-string $snapshotBalance */
    public function __construct(
        public string $id,
        public string $accountId,
        public int $lastSeq,
        public ?string $lastEntryId,
        public string $snapshotBalance,
        public DateTimeImmutable $asOf,
    ) {}
}
