<?php

declare(strict_types=1);

namespace Billing\Application\Reservations;

use Billing\Contracts\PackageUsageSettlementDecision;
use Billing\Contracts\PackageUsageSettlementPort;

/**
 * Bridges package invocation usage admission, capture, proven-not-sent release, and unknown retention
 * onto the canonical Commerce ReserveCredits and SettleReservation owners.
 */
final readonly class SettlePackageUsage
{
    public function __construct(
        private ReserveCredits $reserve,
        private SettleReservation $settle,
        private PackageUsageSettlementPort $protocol,
    ) {}

    public function admit(
        string $callerService,
        string $operationId,
        string $requestHash,
        string $accountRef,
        int $amountMinor,
        string $purpose,
        int $leaseSeconds = 300,
    ): PackageUsageSettlementDecision {
        $gate = $this->protocol->admitPackageInvocation(
            callerService: $callerService,
            operationId: $operationId,
            requestHash: $requestHash,
            accountRef: $accountRef,
            amountMinor: $amountMinor,
            purpose: $purpose,
            leaseSeconds: $leaseSeconds,
        );
        if (! $gate->allowed) {
            return $gate;
        }

        try {
            $normalizedHash = strlen($requestHash) === 64 ? $requestHash : hash('sha256', $requestHash);
            $out = $this->reserve->reserve(
                caller: $callerService,
                operationId: $operationId,
                requestHash: $normalizedHash,
                accountRef: $accountRef,
                amountMinor: $amountMinor,
                purpose: $purpose,
                leaseSeconds: $leaseSeconds,
            );
        } catch (ReservationRejected $e) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: $e->idempotency ? 'idempotency_conflict' : 'denied',
                operationId: $operationId,
                reason: $e->reason,
                metadata: $gate->metadata,
            );
        }

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: 'reserved',
            operationId: $operationId,
            reservationId: $out['reservation']->id,
            accountId: $out['reservation']->account_ref,
            replayed: $out['replayed'],
            metadata: array_merge($gate->metadata, [
                'lease_expires_at' => $out['reservation']->lease_until->toIso8601ZuluString(),
            ]),
        );
    }

    public function captureKnown(
        string $callerService,
        string $reservationId,
        string $usageEventId,
        int $usageVersion,
        string $certainty,
        string $stage,
        int $requestCount,
        int $amountMinor,
        ?string $supersedesEventId = null,
    ): PackageUsageSettlementDecision {
        if ($certainty !== 'actual' || $stage !== 'complete' || $requestCount !== 1 || $amountMinor < 1) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: 'manual_resolution_required',
                operationId: 'capture:'.$reservationId,
                reservationId: $reservationId,
                reason: 'commerce.package_usage_not_confirmable_for_capture',
            );
        }
        if (($usageVersion === 1) !== ($supersedesEventId === null) || $supersedesEventId === $usageEventId) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: 'invalid_replacement_chain',
                operationId: 'capture:'.$reservationId,
                reservationId: $reservationId,
                reason: 'commerce.invalid_usage_replacement_chain',
            );
        }

        $gate = $this->protocol->settleKnownInvocation(
            callerService: $callerService,
            reservationId: $reservationId,
            usageEventId: $usageEventId,
            usageVersion: $usageVersion,
            certainty: $certainty,
            stage: $stage,
            requestCount: $requestCount,
            amountMinor: $amountMinor,
            supersedesEventId: $supersedesEventId,
        );
        if (! $gate->allowed) {
            return $gate;
        }

        try {
            $row = $this->settle->capture($callerService, $reservationId, $amountMinor);
        } catch (ReservationRejected $e) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: $e->idempotency ? 'idempotency_conflict' : 'rejected',
                operationId: 'capture:'.$reservationId,
                reservationId: $reservationId,
                reason: $e->reason,
                metadata: $gate->metadata,
            );
        }

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: $row->state,
            operationId: 'capture:'.$reservationId,
            reservationId: $row->id,
            accountId: $row->account_ref,
            capturedMinor: $row->captured_minor,
            replayed: $gate->replayed,
            metadata: $gate->metadata,
        );
    }

    public function releaseProvenNotSent(
        string $callerService,
        string $reservationId,
        string $stage,
        int $requestCount,
        bool $possibleCost,
        string $provenNotSentReason,
    ): PackageUsageSettlementDecision {
        if ($provenNotSentReason === '' || $stage !== 'refused' || $requestCount !== 0 || $possibleCost !== false) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: 'manual_resolution_required',
                operationId: 'release:'.$reservationId,
                reservationId: $reservationId,
                reason: 'commerce.cannot_release_possible_or_unknown_provider_cost',
            );
        }

        $gate = $this->protocol->releaseProvenNotSentInvocation(
            callerService: $callerService,
            reservationId: $reservationId,
            stage: $stage,
            requestCount: $requestCount,
            possibleCost: $possibleCost,
            provenNotSentReason: $provenNotSentReason,
        );
        if (! $gate->allowed) {
            return $gate;
        }

        try {
            $row = $this->settle->release($callerService, $reservationId);
        } catch (ReservationRejected $e) {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: 'rejected',
                operationId: 'release:'.$reservationId,
                reservationId: $reservationId,
                reason: $e->reason,
                metadata: $gate->metadata,
            );
        }

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: $row->state,
            operationId: 'release:'.$reservationId,
            reservationId: $row->id,
            accountId: $row->account_ref,
            replayed: $gate->replayed,
            metadata: $gate->metadata,
        );
    }

    public function holdUnknown(
        string $callerService,
        string $reservationId,
        string $invocationId,
        string $reason = 'provider_outcome_unknown',
    ): PackageUsageSettlementDecision {
        $gate = $this->protocol->inspectUnknownInvocation(
            callerService: $callerService,
            reservationId: $reservationId,
            invocationId: $invocationId,
            reason: $reason,
        );
        if (! $gate->allowed) {
            return $gate;
        }

        $row = $this->settle->status($callerService, $reservationId);

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: $row->state === 'expired' ? 'retained_expired_unknown' : 'retained_unknown',
            operationId: 'status:'.$reservationId,
            reservationId: $row->id,
            accountId: $row->account_ref,
            reason: $reason,
            metadata: array_merge($gate->metadata, [
                'derived_state' => $row->state,
                'lease_expires_at' => $row->lease_until->toIso8601ZuluString(),
            ]),
        );
    }
}
