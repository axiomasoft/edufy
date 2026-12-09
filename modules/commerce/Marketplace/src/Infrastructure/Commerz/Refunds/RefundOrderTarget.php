<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Refunds;

final readonly class RefundOrderTarget
{
    public function __construct(
        public string $orderId,
        public string $orderLineId,
        public string $sellerRef,
        public ?string $returnId,
        public string $grantId,
        public int $lineTotalMinor,
        public int $taxMinor,
    ) {}
}
