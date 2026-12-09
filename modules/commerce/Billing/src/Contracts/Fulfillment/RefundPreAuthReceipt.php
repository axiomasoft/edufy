<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class RefundPreAuthReceipt
{
    public function __construct(
        public ?string $freezeToken,
        public int $frozenCreditsMinor,
        public int $maxRefundableMinor,
        public int $taxMinor,
        public ?string $blockedReason = null,
    ) {}
}
