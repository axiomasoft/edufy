<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Contracts\PaymentProviderPort;
use LogicException;

final readonly class FakePaymentProvider implements PaymentProviderPort
{
    public function createPayment(
        string $invoiceId,
        string $amount,
        string $currency,
        array $metadata = [],
    ): array {
        $externalId = is_string($metadata['external_id'] ?? null) ? $metadata['external_id'] : fake()->uuid();

        return [
            'external_id' => $externalId,
            'confirmation_url' => null,
        ];
    }

    public function verifyWebhook(string $provider, array $headers, array $payload): array
    {
        $externalEventId = is_string($payload['external_event_id'] ?? null) ? $payload['external_event_id'] : null;
        if ($externalEventId === null || $externalEventId === '') {
            throw new LogicException('Webhook payload must include external_event_id.');
        }

        $eventType = is_string($payload['event_type'] ?? null)
            ? $payload['event_type']
            : (is_string($payload['event'] ?? null) ? $payload['event'] : 'payment.succeeded');

        $externalPaymentId = is_string($payload['external_payment_id'] ?? null)
            ? $payload['external_payment_id']
            : (is_string($payload['payment_id'] ?? null) ? $payload['payment_id'] : null);

        return [
            'external_event_id' => $externalEventId,
            'event_type' => $eventType,
            'external_payment_id' => $externalPaymentId,
            'payload' => $payload,
        ];
    }

    public function refund(string $paymentId, string $amount, array $metadata = []): void
    {
        // Refund orchestration stays in RefundPayment action.
    }
}
