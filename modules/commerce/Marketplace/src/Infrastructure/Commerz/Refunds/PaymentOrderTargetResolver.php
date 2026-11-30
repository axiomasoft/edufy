<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Refunds;

interface PaymentOrderTargetResolver
{
    /** @throws RefundTargetNotFoundException|AmbiguousRefundTargetException */
    public function resolveForRefund(string $refundReference, string $paymentReference): RefundOrderTarget;
}
