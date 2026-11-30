<?php

declare(strict_types=1);

namespace Billing\Contracts\Payments;

interface BillingPaymentPort
{
    public function initiateAcquiringPayment(CheckoutPaymentRequest $request): CheckoutPaymentStatus;

    public function findPaymentByReference(string $reference): ?CheckoutPaymentStatus;

    public function initiateRefund(CheckoutRefundRequest $request): CheckoutRefundStatus;

    public function findRefundByReference(string $reference): ?CheckoutRefundStatus;

    public function issueB2bInvoice(CheckoutPaymentRequest $request): CheckoutPaymentStatus;
}
