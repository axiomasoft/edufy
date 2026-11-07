<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface PackageUsageSettlementPort
{
    public function admitPackageInvocation(
        string $callerService,
        string $operationId,
        string $requestHash,
        string $accountRef,
        int $amountMinor,
        string $purpose,
        int $leaseSeconds,
    ): PackageUsageSettlementDecision;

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
    ): PackageUsageSettlementDecision;

    public function releaseProvenNotSentInvocation(
        string $callerService,
        string $reservationId,
        string $stage,
        int $requestCount,
        bool $possibleCost,
        string $provenNotSentReason,
    ): PackageUsageSettlementDecision;

    public function inspectUnknownInvocation(
        string $callerService,
        string $reservationId,
        string $invocationId,
        string $reason,
    ): PackageUsageSettlementDecision;
}
