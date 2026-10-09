<?php

declare(strict_types=1);

namespace Billing\Infrastructure\Payments;

use Billing\Contracts\PaymentProviderPort;
use Billing\Domain\Enums\PaymentProvider;
use Billing\Infrastructure\Composition\OwnerAdmission;
use LogicException;

final readonly class PaymentProviderManager implements PaymentProviderPort
{
    public function __construct(
        private NullPaymentProvider|false|null $null = null,
        private ManualPaymentProvider|false|null $manual = null,
        private FakePaymentProvider|false|null $fake = null,
    ) {}

    public function createPayment(
        string $invoiceId,
        string $amount,
        string $currency,
        array $metadata = [],
    ): array {
        return $this->driver()->createPayment(
            invoiceId: $invoiceId,
            amount: $amount,
            currency: $currency,
            metadata: $metadata,
        );
    }

    public function verifyWebhook(string $provider, array $headers, array $payload): array
    {
        return $this->driver()->verifyWebhook(provider: $provider, headers: $headers, payload: $payload);
    }

    public function refund(string $paymentId, string $amount, array $metadata = []): void
    {
        $this->driver()->refund(paymentId: $paymentId, amount: $amount, metadata: $metadata);
    }

    public function acceptsWebhooks(): bool
    {
        $driver = config(key: 'billing.payment.driver');

        return is_string($driver) && $driver !== '';
    }

    public function resolveProviderEnum(): PaymentProvider
    {
        $driver = config(key: 'billing.payment.driver');

        return match (is_string($driver) ? $driver : '') {
            'manual' => PaymentProvider::Manual,
            'bank_transfer' => PaymentProvider::BankTransfer,
            default => throw new LogicException('Payment provider driver is not configured.'),
        };
    }

    private function driver(): PaymentProviderPort
    {
        $configured = config(key: 'billing.payment.driver');
        $driver = is_string($configured) ? $configured : '';

        return match ($driver) {
            'manual' => OwnerAdmission::resolve($this->manual, ManualPaymentProvider::class),
            'bank_transfer' => OwnerAdmission::resolve($this->manual, ManualPaymentProvider::class),
            'fake' => OwnerAdmission::resolve($this->fake, FakePaymentProvider::class),
            '' => OwnerAdmission::resolve($this->null, NullPaymentProvider::class),
            default => throw new LogicException("Payment provider driver [{$driver}] is not registered."),
        };
    }
}
