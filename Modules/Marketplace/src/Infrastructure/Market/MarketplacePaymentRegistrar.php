<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Market;

use Billing\Application\Payments\RegisterPayment;
use Identity\Domain\Models\User;
use Illuminate\Support\Str;

final readonly class MarketplacePaymentRegistrar
{
    public function __construct(private RegisterPayment $payments) {}

    public function registerPending(
        string $buyerId,
        string $amount,
        string $currency,
        ?string $externalId = null,
    ): string {
        $externalId ??= (string) Str::uuid7();

        return $this->payments->executeForBuyer(
            buyerId: $buyerId,
            customerType: (new User)->getMorphClass(),
            amount: $amount,
            currency: $currency,
            externalId: $externalId,
        );
    }
}
