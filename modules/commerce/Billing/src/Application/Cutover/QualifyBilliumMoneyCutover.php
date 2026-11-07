<?php

declare(strict_types=1);

namespace Billing\Application\Cutover;

use Billing\Contracts\Cutover\BilliumCutoverDecision;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
use InvalidArgumentException;

/**
 * Qualifies the separate Billium financial adapter candidate: balances/reservation/usage IDs,
 * units/precision/backfill, and sandbox/live unknown/lost-accept/reconcile while preserving
 * current Edufy Billing financial writer custody until explicit cutover admission (I44 / H06).
 */
final readonly class QualifyBilliumMoneyCutover
{
    public function __construct(
        private BilliumCutoverQualificationPort $port,
    ) {}

    public function qualifyParity(
        string $accountId,
        string $reservationId,
        string $usageEventId,
        int $amountMinor,
        string $currency,
        int $precisionScale,
        int $backfillSeq,
        bool $cutoverAdmitted = false,
    ): BilliumCutoverDecision {
        foreach ([$accountId, $reservationId, $usageEventId] as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('billium_cutover_missing_identifier');
            }
        }
        if ($currency !== 'RUB' || $precisionScale !== 2) {
            throw new InvalidArgumentException('billium_cutover_requires_rub_minor_precision_scale_2');
        }
        if ($amountMinor <= 0 || $backfillSeq < 1) {
            throw new InvalidArgumentException('billium_cutover_requires_positive_amount_and_seq');
        }

        return $this->port->qualifyAdapterParityAndUnits(
            accountId: $accountId,
            reservationId: $reservationId,
            usageEventId: $usageEventId,
            amountMinor: $amountMinor,
            currency: $currency,
            precisionScale: $precisionScale,
            backfillSeq: $backfillSeq,
            cutoverAdmitted: $cutoverAdmitted,
        );
    }

    public function reconcileExternalOutcome(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $providerOutcome,
        int $amountMinor,
        bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt {
        foreach ([$accountId, $reservationId, $operationId] as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('billium_reconcile_missing_identifier');
            }
        }
        if (! in_array($providerOutcome, ['timeout_unknown', 'lost_accept', 'confirmed_settled', 'proven_not_sent'], true)) {
            throw new InvalidArgumentException('billium_reconcile_invalid_provider_outcome');
        }
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('billium_reconcile_amount_must_be_positive');
        }

        return $this->port->reconcileExternalMoneyOutcome(
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            providerOutcome: $providerOutcome,
            amountMinor: $amountMinor,
            cutoverAdmitted: $cutoverAdmitted,
        );
    }
}
