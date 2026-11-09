<?php

declare(strict_types=1);

namespace Billing\Contracts;

/**
 * Stub decision value object for external Billium financial-holder authority and usage-billing reconciliation.
 *
 * @param  array<string, mixed>  $metadata
 */
final readonly class CreditAccountAuthorityDecision
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public bool $allowed,
        public string $reason,
        public ?string $canonicalAccountId = null,
        public string $billingStatus = 'unknown',
        public ?string $holderId = null,
        public array $metadata = [],
    ) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function allow(
        string $reason = 'billium.authorized',
        ?string $canonicalAccountId = null,
        string $billingStatus = 'reconciled',
        ?string $holderId = null,
        array $metadata = [],
    ): self {
        return new self(
            allowed: true,
            reason: $reason,
            canonicalAccountId: $canonicalAccountId,
            billingStatus: $billingStatus,
            holderId: $holderId,
            metadata: $metadata,
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function deny(
        string $reason,
        string $billingStatus = 'unknown',
        array $metadata = [],
    ): self {
        return new self(
            allowed: false,
            reason: $reason,
            canonicalAccountId: null,
            billingStatus: $billingStatus,
            holderId: null,
            metadata: $metadata,
        );
    }
}
