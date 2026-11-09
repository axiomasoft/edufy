<?php

declare(strict_types=1);

namespace Billing\Contracts\Cutover;

/**
 * Receipt for sandbox/live unknown, lost-accept, and reconciled external money states (I44 / H06).
 */
final readonly class ExternalMoneyReconciliationReceipt
{
    public function __construct(
        public string $status,
        public string $accountId,
        public string $reservationId,
        public string $operationId,
        public string $providerOutcome,
        public string $reservationState,
        public int $amountMinor,
        public string $writerCustodyOwner,
        public bool $cutoverAdmitted,
        public bool $replayed = false,
        public ?string $reason = null,
        public ?string $witnessKind = null,
    ) {}
}
