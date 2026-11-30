<?php

declare(strict_types=1);

namespace Billing\Contracts\Payments;

final readonly class CheckoutPaymentRequest
{
    /** @param list<array{id:string, component:string, name:string, quantity:int, total:int, tax:int}> $lines Frozen Sales lines and delivery charges. */
    public function __construct(
        public string $paymentReference,
        public string $orderRef,
        public string $orderNumber,
        public int $amountMinor,
        public string $currency,
        public ?string $customerRef,
        public \DateTimeImmutable $placedAt,
        public ?string $customerEmail = null,
        public int $taxMinor = 0,
        public array $lines = [],
    ) {}
}
