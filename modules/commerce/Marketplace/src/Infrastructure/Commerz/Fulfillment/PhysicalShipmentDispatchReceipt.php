<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Fulfillment;

final readonly class PhysicalShipmentDispatchReceipt
{
    public function __construct(public string $shipmentDispatchId)
    {
        if (trim($shipmentDispatchId) === '') {
            throw new \InvalidArgumentException('A durable shipment dispatch ID is required.');
        }
    }
}
