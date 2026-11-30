<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class RefundPreAuthRequest
{
    public function __construct(
        public string $refundReference,
        public string $grantId,
        public int $lineTotalMinor,
        public int $requestedAmountMinor,
        public int $taxMinor,
    ) {}
}
