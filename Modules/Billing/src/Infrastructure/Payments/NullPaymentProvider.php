<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Contracts\PaymentProviderPort;
use LogicException;

final readonly class NullPaymentProvider implements PaymentProviderPort
{
    public function createPayment(
        string $invoiceId,
        string $amount,
        string $currency,
        array $metadata = [],
    ): array {
        throw new LogicException('Payment provider driver is not configured.');
    }

    public function verifyWebhook(string $provider, array $headers, array $payload): array
    {
        throw new LogicException('Payment provider driver is not configured.');
    }

    public function refund(string $paymentId, string $amount, array $metadata = []): void
    {
        throw new LogicException('Payment provider driver is not configured.');
    }
}
