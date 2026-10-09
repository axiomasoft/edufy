<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Billing\Application\Payments\RegisterPayment;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;

final readonly class MarketplacePaymentRegistrar
{
    public function __construct(private RegisterPayment|false|null $payments = null) {}

    public function registerPending(
        string $buyerId,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.infrastructure.market.marketplacepaymentregistrar.registerPending');
        $externalId ??= (string) Str::uuid7();

        return \Marketplace\Infrastructure\Composition\OwnerAdmission::resolve($this->payments, \Billing\Application\Payments\RegisterPayment::class)->executeForBuyer(
            buyerId: $buyerId,
            customerType: (new User)->getMorphClass(),
            amount: $amount,
            currency: $currency,
            externalId: $externalId,
        );
    }
}
