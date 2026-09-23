<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Billing\Domain\Enums\PaymentProvider;
use Billing\Domain\Enums\PaymentStatus;
use Billing\Domain\Models\Payment;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;

final readonly class MarketplacePaymentRegistrar
{
    public function registerPending(
        string $buyerId,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string {
        $externalId ??= (string) Str::uuid7();

        $payment = Payment::query()->create([
            'invoice_id' => null,
            'customer_type' => (new User)->getMorphClass(),
            'customer_id' => $buyerId,
            'provider' => PaymentProvider::Yookassa->value,
            'external_id' => $externalId,
            'amount' => $amount,
            'currency' => $currency,
            'status' => PaymentStatus::Pending->value,
        ]);

        $paymentId = $payment->getKey();
        if (! is_string($paymentId)) {
            throw new \LogicException('Payment identifier must be a UUID string.');
        }

        return $paymentId;
    }
}
