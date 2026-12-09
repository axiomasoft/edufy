<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Fulfillment;

interface PhysicalShipmentFulfillmentPort
{
    public function enqueueShipment(string $effectKey, string $orderId, string $lineId, int $quantity): PhysicalShipmentDispatchReceipt;
}
