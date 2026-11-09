<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Billing\Contracts\PackageUsageSettlementDecision;
use Billing\Contracts\PackageUsageSettlementPort;

/**
 * SYNTHETIC test witness for P08 (I29): AgenTools / Billium package invocation usage
 * admission, capture, proven-not-sent release, and unknown retention.
 */
final class SyntheticPackageUsageWitness implements PackageUsageSettlementPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_AGENTOOLS_BILLIUM_USAGE_P08_WITNESS';

    /** @var array<string, list<array{event_id: string, version: int, amount_minor: int, supersedes: ?string}>> */
    private array $settledByReservation = [];

    /** @var array<string, string> */
    private array $releasedByReservation = [];

    /** @var array<string, array{invocation_id: string, reason: string}> */
    private array $unknownByReservation = [];

    public function admitPackageInvocation(
        string $callerService,
        string $operationId,
        string $requestHash,
        string $accountRef,
        int $amountMinor,
        string $purpose,
        int $leaseSeconds,
    ): PackageUsageSettlementDecision {
        if ($amountMinor <= 0 || trim($purpose) === '') {
            return new PackageUsageSettlementDecision(
                allowed: false,
                status: 'denied',
                operationId: $operationId,
                reason: 'billium.invalid_package_invocation_budget',
                metadata: ['witness' => self::WITNESS_KIND],
            );
        }

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: 'admitted',
            operationId: $operationId,
            accountId: $accountRef,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'caller' => $callerService,
                'purpose' => $purpose,
            ],
        );
    }

    public function settleKnownInvocation(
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
        $history = $this->settledByReservation[$reservationId] ?? [];

        foreach ($history as $entry) {
            if ($entry['event_id'] === $usageEventId) {
                if ($entry['version'] === $usageVersion && $entry['amount_minor'] === $amountMinor) {
                    return new PackageUsageSettlementDecision(
                        allowed: true,
                        status: 'captured',
                        operationId: 'capture:'.$reservationId,
                        reservationId: $reservationId,
                        capturedMinor: $amountMinor,
                        replayed: true,
                        metadata: [
                            'witness' => self::WITNESS_KIND,
                            'usage_event_id' => $usageEventId,
                            'usage_version' => $usageVersion,
                        ],
                    );
                }

                return new PackageUsageSettlementDecision(
                    allowed: false,
                    status: 'idempotency_conflict',
                    operationId: 'capture:'.$reservationId,
                    reservationId: $reservationId,
                    reason: 'billium.duplicate_usage_event_conflict',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
        }

        if ($usageVersion > 1) {
            $last = $history === [] ? null : $history[count($history) - 1];
            if ($last === null || $last['event_id'] !== $supersedesEventId || $usageVersion !== $last['version'] + 1) {
                return new PackageUsageSettlementDecision(
                    allowed: false,
                    status: 'invalid_replacement_chain',
                    operationId: 'capture:'.$reservationId,
                    reservationId: $reservationId,
                    reason: 'billium.supersedes_event_not_found',
                    metadata: ['witness' => self::WITNESS_KIND],
                );
            }
        }

        $this->settledByReservation[$reservationId][] = [
            'event_id' => $usageEventId,
            'version' => $usageVersion,
            'amount_minor' => $amountMinor,
            'supersedes' => $supersedesEventId,
        ];

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: 'captured',
            operationId: 'capture:'.$reservationId,
            reservationId: $reservationId,
            capturedMinor: $amountMinor,
            replayed: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'usage_event_id' => $usageEventId,
                'usage_version' => $usageVersion,
                'supersedes_event_id' => $supersedesEventId,
            ],
        );
    }

    public function releaseProvenNotSentInvocation(
        string $callerService,
        string $reservationId,
        string $stage,
        int $requestCount,
        bool $possibleCost,
        string $provenNotSentReason,
    ): PackageUsageSettlementDecision {
        $replayed = isset($this->releasedByReservation[$reservationId]);
        $this->releasedByReservation[$reservationId] = $provenNotSentReason;

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: 'released',
            operationId: 'release:'.$reservationId,
            reservationId: $reservationId,
            replayed: $replayed,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'proven_not_sent_reason' => $provenNotSentReason,
            ],
        );
    }

    public function inspectUnknownInvocation(
        string $callerService,
        string $reservationId,
        string $invocationId,
        string $reason,
    ): PackageUsageSettlementDecision {
        $this->unknownByReservation[$reservationId] = [
            'invocation_id' => $invocationId,
            'reason' => $reason,
        ];

        return new PackageUsageSettlementDecision(
            allowed: true,
            status: 'retained_unknown',
            operationId: 'status:'.$reservationId,
            reservationId: $reservationId,
            reason: $reason,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'invocation_id' => $invocationId,
                'auto_released' => false,
            ],
        );
    }
}
