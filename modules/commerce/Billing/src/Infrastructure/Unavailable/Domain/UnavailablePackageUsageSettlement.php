<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Unavailable\Domain;

use Billing\Contracts\PackageUsageSettlementDecision;
use Billing\Contracts\PackageUsageSettlementPort;
use Edufy\Runtime\CapabilityUnavailable;

final class UnavailablePackageUsageSettlement implements PackageUsageSettlementPort
{
    public function admitPackageInvocation(
        string $callerService,
        string $operationId,
        string $requestHash,
        string $accountRef,
        int $amountMinor,
        string $purpose,
        int $leaseSeconds,
    ): PackageUsageSettlementDecision {
        throw new CapabilityUnavailable('commerce.package_usage.settlement', 'commerce', 'production_usage_admission_protocol_not_configured');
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
        throw new CapabilityUnavailable('commerce.package_usage.settlement', 'commerce', 'production_usage_admission_protocol_not_configured');
    }

    public function releaseProvenNotSentInvocation(
        string $callerService,
        string $reservationId,
        string $stage,
        int $requestCount,
        bool $possibleCost,
        string $provenNotSentReason,
    ): PackageUsageSettlementDecision {
        throw new CapabilityUnavailable('commerce.package_usage.settlement', 'commerce', 'production_usage_admission_protocol_not_configured');
    }

    public function inspectUnknownInvocation(
        string $callerService,
        string $reservationId,
        string $invocationId,
        string $reason,
    ): PackageUsageSettlementDecision {
        throw new CapabilityUnavailable('commerce.package_usage.settlement', 'commerce', 'production_usage_admission_protocol_not_configured');
    }
}
