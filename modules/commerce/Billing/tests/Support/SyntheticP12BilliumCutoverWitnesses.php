<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Billing\Contracts\Cutover\BilliumCutoverDecision;
use Billing\Contracts\Cutover\BilliumCutoverQualificationPort;
use Billing\Contracts\Cutover\ExternalMoneyReconciliationReceipt;
use RuntimeException;

final class SyntheticP12BilliumCutoverWitnesses implements BilliumCutoverQualificationPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_BILLIUM_CUTOVER_P12_WITNESS';

    /** @var array<string, array<string, mixed>> */
    public array $parityRecords = [];

    /** @var array<string, array<string, mixed>> */
    public array $reservations = [];

    public int $lastBackfillSeq = 0;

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
        $key = $accountId.':'.$reservationId.':'.$usageEventId;
        if (isset($this->parityRecords[$key])) {
            $existing = $this->parityRecords[$key];
            if ($existing['amount_minor'] !== $amountMinor || $existing['backfill_seq'] !== $backfillSeq) {
                throw new RuntimeException('billium_parity_binding_conflict');
            }

            return new BilliumCutoverDecision(
                qualified: true,
                status: $cutoverAdmitted ? 'cutover_admitted' : 'candidate_qualified_custody_retained',
                accountId: $accountId,
                reservationId: $reservationId,
                usageEventId: $usageEventId,
                amountMinor: $amountMinor,
                currency: $currency,
                precisionScale: $precisionScale,
                backfillSeq: $backfillSeq,
                writerCustodyOwner: 'edufy.billing',
                cutoverAdmitted: false,
                reason: 'writer_custody_preserved_with_edufy_billing',
                replayed: true,
                witnessKind: self::WITNESS_KIND,
            );
        }

        if ($backfillSeq <= $this->lastBackfillSeq) {
            throw new RuntimeException('non_monotonic_backfill_sequence');
        }
        $this->lastBackfillSeq = $backfillSeq;

        $this->parityRecords[$key] = [
            'account_id' => $accountId,
            'reservation_id' => $reservationId,
            'usage_event_id' => $usageEventId,
            'amount_minor' => $amountMinor,
            'backfill_seq' => $backfillSeq,
        ];

        return new BilliumCutoverDecision(
            qualified: true,
            status: 'candidate_qualified_custody_retained',
            accountId: $accountId,
            reservationId: $reservationId,
            usageEventId: $usageEventId,
            amountMinor: $amountMinor,
            currency: $currency,
            precisionScale: $precisionScale,
            backfillSeq: $backfillSeq,
            writerCustodyOwner: 'edufy.billing',
            cutoverAdmitted: false,
            reason: $cutoverAdmitted ? 'cutover_gate_requires_separate_production_authorization' : 'writer_custody_preserved_with_edufy_billing',
            replayed: false,
            witnessKind: self::WITNESS_KIND,
        );
    }

    public function reconcileExternalMoneyOutcome(
        string $accountId,
        string $reservationId,
        string $operationId,
        string $providerOutcome,
        int $amountMinor,
        bool $cutoverAdmitted = false,
    ): ExternalMoneyReconciliationReceipt {
        $existing = $this->reservations[$reservationId] ?? null;
        if ($existing !== null && $existing['operation_id'] === $operationId && $existing['provider_outcome'] === $providerOutcome) {
            return new ExternalMoneyReconciliationReceipt(
                status: $existing['status'],
                accountId: $accountId,
                reservationId: $reservationId,
                operationId: $operationId,
                providerOutcome: $providerOutcome,
                reservationState: $existing['reservation_state'],
                amountMinor: $amountMinor,
                writerCustodyOwner: 'edufy.billing',
                cutoverAdmitted: false,
                replayed: true,
                reason: $existing['reason'],
                witnessKind: self::WITNESS_KIND,
            );
        }

        // Prevent releasing an unknown reservation unless explicitly proven_not_sent or confirmed_settled
        if ($existing !== null && $existing['reservation_state'] === 'captured' && $providerOutcome === 'proven_not_sent') {
            throw new RuntimeException('cannot_release_already_captured_reservation');
        }

        [$status, $resState, $reason] = match ($providerOutcome) {
            'timeout_unknown', 'lost_accept' => [
                'held_unknown_pending_reconcile',
                'reserved_unknown_hold',
                'external_outcome_unknown_reservation_retained',
            ],
            'confirmed_settled' => [
                'reconciled_captured',
                'captured',
                'external_settlement_confirmed_once',
            ],
            'proven_not_sent' => [
                'reconciled_released',
                'released',
                'proven_before_dispatch_safe_release',
            ],
        };

        $this->reservations[$reservationId] = [
            'account_id' => $accountId,
            'operation_id' => $operationId,
            'provider_outcome' => $providerOutcome,
            'status' => $status,
            'reservation_state' => $resState,
            'amount_minor' => $amountMinor,
            'reason' => $reason,
        ];

        return new ExternalMoneyReconciliationReceipt(
            status: $status,
            accountId: $accountId,
            reservationId: $reservationId,
            operationId: $operationId,
            providerOutcome: $providerOutcome,
            reservationState: $resState,
            amountMinor: $amountMinor,
            writerCustodyOwner: 'edufy.billing',
            cutoverAdmitted: false,
            replayed: false,
            reason: $reason,
            witnessKind: self::WITNESS_KIND,
        );
    }
}
