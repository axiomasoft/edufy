<?php

declare(strict_types=1);

namespace Billing\Contracts\Payments;

final readonly class CheckoutRefundRequest
{
    public function __construct(
        public string $refundReference,
        public string $paymentReference,
        public int $amountMinor,
        public string $currency,
        public string $freezeToken,
        public \DateTimeImmutable $requestedAt,
        public ?string $reason,
    ) {}
}
