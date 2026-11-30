<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Sellables;

use Closure;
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
    public const string CATALOG = 'marketplace.sellables.published_tariff_plans';

    /**
     * @param Closure(list<string>): array<string, array{sku: string, name: string, price_minor: int, currency: string, tax_class: ?string}> $publishedPlans
     */
    public function __construct(private Closure $publishedPlans) {}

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

        $plans = ($this->publishedPlans)(array_values(array_unique($ids)));
        $snapshots = [];
        foreach ($refs as $ref) {
            $plan = $plans[strtolower($ref->id)] ?? null;
            if ($ref->type !== $this->key() || $plan === null) {
                continue;
            }

            $snapshots[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: $plan['sku'],
                name: $plan['name'],
                kind: SellableKind::Service,
                requiresShipping: false,
                basePrice: Money::ofMinor($plan['price_minor'], Currency::of($plan['currency'])),
                taxClass: $plan['tax_class'],
                sellerRef: SellerRef::of('seller', 'edufy_platform'),
            );
        }

        return $snapshots;
    }
}
