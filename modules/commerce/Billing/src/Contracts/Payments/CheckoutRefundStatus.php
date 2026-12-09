<?php

declare(strict_types=1);

namespace Billing\Contracts\Payments;

final readonly class CheckoutRefundStatus
{
    public function __construct(
        public string $status,
        public string $billiumRefundRef,
    ) {}
}
