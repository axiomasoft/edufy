<?php

declare(strict_types=1);

namespace Billing\Contracts\Cutover;

interface BilliumCutoverQualificationPort
{
    public function qualifyAdapterParityAndUnits(
        string $accountId,
        string $reservationId,
        string $usageEventId,
        int $amountMinor,
        string $currency,
        int $precisionScale,
        int $backfillSeq,
        bool $cutoverAdmitted = false,
    ): BilliumCutoverDecision;

    public function reconcileExternalMoneyOutcome(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $providerOutcome,
        int $amountMinor,
        bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt;
}
