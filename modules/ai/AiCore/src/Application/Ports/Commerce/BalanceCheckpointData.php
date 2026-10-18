<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use DateTimeImmutable;

/** Local consumer copy of Billing/Contracts/BalanceCheckpointData (owner: commerce); owner protocol integration pending. */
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
