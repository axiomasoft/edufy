<?php

declare(strict_types=1);

namespace Billing\Contracts\Cutover;

/**
 * Qualification decision for the separate Billium financial adapter candidate (I44 / H06).
 * Preserves current Edufy Billing writer custody until explicit cutover admission.
 */
final readonly class BilliumCutoverDecision
{
    public function __construct(
        public bool $qualified,
        public string $status,
        public string $accountId,
        public string $reservationId,
        public string $usageEventId,
        public int $amountMinor,
        public string $currency,
        public int $precisionScale,
        public int $backfillSeq,
        public string $writerCustodyOwner,
        public bool $cutoverAdmitted,
        public ?string $reason = null,
        public bool $replayed = false,
        public ?string $witnessKind = null,
    ) {}
}
