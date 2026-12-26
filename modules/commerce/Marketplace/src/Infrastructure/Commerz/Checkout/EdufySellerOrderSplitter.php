<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Checkout;

use Commerz\Context\CommerceContext;
use Commerz\Identity\SellableRef;
use Commerz\Identity\SellerRef;
use Commerz\Ports\Sellables\Contracts\SellableProvider;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;
use Marketplace\Infrastructure\Commerz\SchoolPortalChannelOwner;

final class EdufySellerOrderSplitter implements OrderSplitterPort
{
    /** Catalog variants acquire their seller from the owning storefront, before Sales validates the split. */
    public static function withVariantSellers(SellableProvider $variants): SellableProvider
    {
        return new readonly class($variants) implements SellableProvider
        {
            public function __construct(private SellableProvider $inner) {}

            public function key(): string
            {
                return $this->inner->key();
            }

            public function resolve(array $refs, CommerceContext $context): array
            {
                $items = $this->inner->resolve($refs, $context);
                $school = SchoolPortalChannelOwner::forChannel($context->channel->value);
                $seller = SellerRef::of('seller', $school === null ? 'edufy_platform' : 'school_'.$school);
                foreach ($items as $key => $snapshot) {
                    if ($snapshot->sellerRef === null) {
                        $items[$key] = new SellableSnapshot(...array_replace(get_object_vars($snapshot), ['sellerRef' => $seller]));
                    }
                }

                return $items;
            }
        };
    }

    /** Sales persists options on order lines. Capture the purchased entitlement alongside the price. */
    public static function withFrozenPackTerms(Sellables $inner): Sellables
    {
        return new readonly class($inner) implements Sellables
        {
            public function __construct(private Sellables $inner) {}

            public function resolve(SellableRef $ref, CommerceContext $context): SellableSnapshot
            {
                return $this->freeze($this->inner->resolve($ref, $context));
            }

            public function resolveMany(array $refs, CommerceContext $context): array
            {
                return array_map($this->freeze(...), $this->inner->resolveMany($refs, $context));
            }

            private function freeze(SellableSnapshot $item): SellableSnapshot
            {
                $facts = match ($item->ref->type) {
                    'edufy.ai_pack' => $item->attributes,
                    'edufy.tutor_pack' => $item->attributes + ['step_quantity' => $item->quantityStepPolicy->step],
                    default => [],
                };
                if ($facts === []) {
                    return $item;
                }
                $options = $item->options + ['edufy.pack' => json_encode($facts, JSON_THROW_ON_ERROR)];

                return new SellableSnapshot(...array_replace(get_object_vars($item), ['options' => $options]));
            }
        };
    }

    public function split(QuoteResult $quote): array
    {
        $sellers = [];
        foreach ($quote->lines as $line) {
            $seller = (string) $line->sellable->sellerRef;
            $sellers[$seller][] = $line->lineId;
        }

        return array_values($sellers);
    }
}
