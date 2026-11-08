<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Unavailable\Domain;

use Billing\Contracts\Cutover\BilliumCutoverDecision;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailableBilliumCutoverQualification implements BilliumCutoverQualificationPort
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
    ): BilliumCutoverDecision {
        throw new CapabilityUnavailable('commerce.billing.billium_cutover_qualification', 'commerce', 'qualified_billium_and_sandbox_protocol_not_configured');
    }

    public function reconcileExternalMoneyOutcome(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $providerOutcome,
        int $amountMinor,
        bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt {
        throw new CapabilityUnavailable('commerce.billing.billium_cutover_qualification', 'commerce', 'qualified_billium_and_sandbox_protocol_not_configured');
    }
}
