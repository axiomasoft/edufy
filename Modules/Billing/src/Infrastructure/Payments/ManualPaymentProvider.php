<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Contracts\PaymentProviderPort;
use Illuminate\Support\Str;
use LogicException;

final readonly class ManualPaymentProvider implements PaymentProviderPort
{
    public function createPayment(
        string $invoiceId,
        string $amount,
        string $currency,
        array $metadata = [],
    ): array {
        return [
            'external_id' => (string) Str::uuid7(),
            'confirmation_url' => null,
        ];
    }

    public function verifyWebhook(string $provider, array $headers, array $payload): array
    {
        throw new LogicException('Manual payment provider does not accept webhooks.');
    }

    public function refund(string $paymentId, string $amount, array $metadata = []): void
    {
        // Administrative refund is orchestrated by RefundPayment action.
    }
}
