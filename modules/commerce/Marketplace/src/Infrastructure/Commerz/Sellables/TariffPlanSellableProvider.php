<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Sellables;

use Billing\Contracts\TariffCatalogPort;
use Commerz\Context\CommerceContext;
use Commerz\Identity\SellerRef;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Illuminate\Support\Str;

final readonly class TariffPlanSellableProvider implements SellableProvider
{
    public function __construct(private TariffCatalogPort $catalog) {}

    public function key(): string
    {
        return 'edufy.tariff_plan';
    }

    public function resolve(array $refs, CommerceContext $context): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            if ($ref->type === $this->key() && Str::isUuid($ref->id)) {
                $ids[] = strtolower($ref->id);
            }
        }
        if ($ids === []) {
            return [];
        }

        $plans = $this->catalog->publishedVersions(array_values(array_unique($ids)));
        $snapshots = [];
        foreach ($refs as $ref) {
            $plan = $plans[strtolower($ref->id)] ?? null;
            if ($ref->type !== $this->key() || $plan === null) {
                continue;
            }

            $price = $plan['price_minor'] === null ? null : Money::ofMinor($plan['price_minor'], Currency::of($plan['currency']));
            $snapshots[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: $plan['sku'],
                name: $plan['name'],
                kind: SellableKind::Service,
                requiresShipping: false,
                purchasable: $price !== null,
                unavailableReason: $price === null ? 'marketplace.price_required' : null,
                basePrice: $price,
                taxClass: $plan['tax_class'],
                sellerRef: SellerRef::of('seller', 'edufy_platform'),
            );
        }

        return $snapshots;
    }
}
