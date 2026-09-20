<?php

declare(strict_types=1);

namespace Billing\Contracts;

interface PaymentProviderPort
{
    /**
     * @param  array<string, mixed>  $metadata
     * @return array{external_id: string, confirmation_url: ?string}
     */
    public function createPayment(
        string $invoiceId,
        string $amount,
        string $currency,
        array $metadata = [],
    ): array;

    /**
     * @param  array<string, mixed>  $headers
     * @param  array<string, mixed>  $payload
     * @return array{external_event_id: string, event_type: string, external_payment_id: ?string, payload: array<string, mixed>}
     */
    public function verifyWebhook(string $provider, array $headers, array $payload): array;

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function refund(string $paymentId, string $amount, array $metadata = []): void;
}
