<?php

declare(strict_types=1);

namespace Billing\Contracts;

/** Contract port for registering pending buyer payments across commerce modules. */
interface PaymentRegistrarPort
{
    public function executeForBuyer(
        string $buyerId,
        string $customerType,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string;
}
