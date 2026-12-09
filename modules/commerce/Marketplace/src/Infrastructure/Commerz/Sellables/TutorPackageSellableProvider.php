<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Sellables;

use Commerz\Context\CommerceContext;
use Commerz\Identity\SellerRef;
use Commerz\Measures\QuantityStepPolicy;
use Commerz\Measures\UnitPrice;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class TutorPackageSellableProvider implements SellableProvider
{
    public function key(): string
    {
        return 'edufy.tutor_pack';
    }

    public function resolve(array $refs, CommerceContext $context): array
    {
        $ids = [];
        foreach ($refs as $ref) {
            if ($ref->type === $this->key() && Str::isUuid($ref->id)) {
                $ids[] = $ref->id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $packs = DB::table('mkt_tutor_packs')->whereIn('id', $ids)->where('is_active', true)->get()->keyBy('id');
        $snapshots = [];
        foreach ($refs as $ref) {
            $pack = $packs->get(strtolower($ref->id));
            if ($ref->type !== $this->key() || $pack === null) {
                continue;
            }

            $step = (int) $pack->step_quantity;
            $price = Money::ofMinor((int) $pack->price_minor, Currency::of('RUB'));
            $snapshots[(string) $ref] = new SellableSnapshot(
                ref: $ref,
                sku: $pack->sku,
                name: $pack->title,
                kind: SellableKind::Service,
                requiresShipping: false,
                basePrice: $price,
                taxClass: $pack->tax_class,
                attributes: ['seconds_total' => (int) $pack->seconds_total],
                quantityStepPolicy: new QuantityStepPolicy(min: $step, step: $step, unit: 'h'),
                unitPrice: UnitPrice::of($price, $step, 'h'),
                sellerRef: SellerRef::of('seller', 'tutor_'.$pack->tutor_profile_id),
            );
        }

        return $snapshots;
    }
}
