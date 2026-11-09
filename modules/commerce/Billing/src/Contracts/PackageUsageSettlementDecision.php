<?php

declare(strict_types=1);

namespace Billing\Contracts;

final readonly class PackageUsageSettlementDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public bool $allowed,
        public string $status,
        public string $operationId,
        public ?string $reservationId = null,
        public ?string $accountId = null,
        public ?int $capturedMinor = null,
        public bool $replayed = false,
        public ?string $reason = null,
        public array $metadata = [],
    ) {}
}
