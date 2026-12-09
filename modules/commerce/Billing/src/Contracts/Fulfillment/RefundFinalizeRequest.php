<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class RefundFinalizeRequest
{
    public function __construct(
        public string $refundReference,
        public string $paymentReference,
        public string $freezeToken,
        public int $refundAmountMinor,
        public int $maxRefundableMinor,
        public int $taxMinor,
        public string $currency,
        public \DateTimeImmutable $effectiveAt,
        public ?string $orderLineId = null,
    ) {}
}
