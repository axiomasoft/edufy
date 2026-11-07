<?php

declare(strict_types=1);

namespace Marketplace\Contracts\Cutover;

/**
 * Qualification decision for Marketplace purchase and author payout settlement under Billium cutover (I44 / H06).
 */
final readonly class MarketplaceCutoverDecision
{
    public function __construct(
        public bool $qualified,
        public string $status,
        public string $purchaseId,
        public string $authorId,
        public string $paymentId,
        public string $payoutKey,
        public int $grossMinor,
        public int $commissionMinor,
        public int $netMinor,
        public string $currency,
        public string $externalStatus,
        public bool $settlementHold,
        public string $writerCustodyOwner,
        public bool $cutoverAdmitted,
        public bool $replayed = false,
        public ?string $reason = null,
        public ?string $witnessKind = null,
    ) {}
}
