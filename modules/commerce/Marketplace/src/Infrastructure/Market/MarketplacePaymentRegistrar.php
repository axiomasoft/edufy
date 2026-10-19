<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Billing\Application\Payments\RegisterPayment;
use Billing\Domain\LegacyMorphTypes;
use Illuminate\Support\Str;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

final readonly class MarketplacePaymentRegistrar
{
    public function __construct(private RegisterPayment|false|null $payments = null) {}

    public function registerPending(
        string $buyerId,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string {
        OwnerAdmission::require('commerce.infrastructure.market.marketplacepaymentregistrar.registerPending');
        $externalId ??= (string) Str::uuid7();

        return OwnerAdmission::resolve($this->payments, RegisterPayment::class)->executeForBuyer(
            buyerId: $buyerId,
            customerType: LegacyMorphTypes::USER,
            amount: $amount,
            currency: $currency,
            externalId: $externalId,
        );
    }
}
