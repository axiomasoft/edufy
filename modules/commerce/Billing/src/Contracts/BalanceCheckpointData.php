<?php

declare(strict_types=1);

namespace Billing\Contracts;

use DateTimeImmutable;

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
