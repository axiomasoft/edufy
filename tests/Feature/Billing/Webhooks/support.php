<?php

declare(strict_types=1);

use Billing\Application\Invoices\IssueInvoice;
use Billing\Application\Payments\RegisterPayment;
use Billing\Application\Webhooks\ReceiveProviderWebhook;
use Billing\Domain\Enums\PaymentProvider;
use Illuminate\Support\Str;
use SchoolOrg\Domain\Models\School;

require_once __DIR__.'/../Payments/support.php';

/** @return array{school: School, invoice_id: string, payment_id: string, external_id: string} */
function webhooksPrepaidPurchase(): array
{
    $school = School::factory()->create();
    paymentsSchoolAccount(school: $school);
    paymentsSetPostpaidInvoicing(school: $school, enabled: false);

    $invoiceId = app(IssueInvoice::class)->execute(
        schoolId: $school->id,
        amount: '2500.00',
        items: paymentsCreditPackItems(),
    );

    $externalId = (string) Str::uuid7();
    $paymentId = app(RegisterPayment::class)->execute(
        invoiceId: $invoiceId,
        provider: PaymentProvider::Yookassa,
        externalId: $externalId,
    );

    return [
        'school' => $school,
        'invoice_id' => $invoiceId,
        'payment_id' => $paymentId,
        'external_id' => $externalId,
    ];
}

function webhooksReceiveSucceeded(string $externalPaymentId, string $eventId = 'evt_succeeded'): string
{
    $received = app(ReceiveProviderWebhook::class)->execute(
        provider: 'yookassa',
        headers: [],
        payload: [
            'external_event_id' => $eventId,
            'event_type' => 'payment.succeeded',
            'external_payment_id' => $externalPaymentId,
        ],
    );

    $webhookId = $received['webhook_id'];
    if (! is_string($webhookId) || $webhookId === '') {
        throw new LogicException('Webhook receive must return an id.');
    }

    return $webhookId;
}
