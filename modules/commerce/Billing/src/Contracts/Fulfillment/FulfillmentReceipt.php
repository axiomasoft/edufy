<?php

declare(strict_types=1);

namespace Billing\Contracts\Fulfillment;

final readonly class FulfillmentReceipt
{
    public function __construct(
        public string $downstreamRef,
    ) {}
}
