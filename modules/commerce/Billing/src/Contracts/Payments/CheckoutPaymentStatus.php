<?php

declare(strict_types=1);

namespace Billing\Contracts\Payments;

final readonly class CheckoutPaymentStatus
{
    public function __construct(
        public string $status,
        public string $billiumOperationRef,
        public string $currency,
        public ?int $authorizedMinor = null,
        public ?int $capturedMinor = null,
        public ?string $confirmationUrl = null,
    ) {}
}
