<?php

declare(strict_types=1);

namespace Billing\Contracts;

use Billing\Contracts\Fulfillment\CreditPackFulfillmentRequest;
use Billing\Contracts\Fulfillment\FulfillmentReceipt;
use Billing\Contracts\Fulfillment\PlanFulfillmentRequest;
use Billing\Contracts\Fulfillment\RefundFinalizeRequest;
use Billing\Contracts\Fulfillment\TutorSecondsFulfillmentRequest;

interface CommerceFulfillmentPort
{
    public function fulfillTariffPlanLine(PlanFulfillmentRequest $request): FulfillmentReceipt;

    public function fulfillAiCreditPackLine(CreditPackFulfillmentRequest $request): FulfillmentReceipt;

    public function fulfillTutorPackLine(TutorSecondsFulfillmentRequest $request): FulfillmentReceipt;

    public function finalizeFrozenRefund(RefundFinalizeRequest $request): void;

    public function checkRenewalConsent(string $customerRef, string $paymentMethodRef): bool;
}
