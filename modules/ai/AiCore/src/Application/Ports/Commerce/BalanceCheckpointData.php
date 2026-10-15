<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

use DateTimeImmutable;

/** Local consumer copy of Billing/Contracts/BalanceCheckpointData (owner: commerce); disposition pending:C4.2 (A2.4; consumer wiring re-pointed from closed C4.1). */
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
