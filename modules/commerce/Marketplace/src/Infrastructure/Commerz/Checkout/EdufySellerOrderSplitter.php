<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Checkout;

use Marketplace\Infrastructure\Commerz\SchoolPortalChannelOwner;
use Commerz\Quotes\Data\QuoteResult;
use Commerz\Sales\Checkout\Contracts\OrderSplitterPort;

final class EdufySellerOrderSplitter implements OrderSplitterPort
{
    /** Catalog variants acquire their seller from the owning storefront, before Sales validates the split. */
    public static function withVariantSellers(\Commerz\Ports\Sellables\Contracts\SellableProvider $variants): \Commerz\Ports\Sellables\Contracts\SellableProvider
    {
        return new readonly class($variants) implements \Commerz\Ports\Sellables\Contracts\SellableProvider {
            public function __construct(private \Commerz\Ports\Sellables\Contracts\SellableProvider $inner) {}

            public function key(): string
            {
                return $this->inner->key();
            }

            public function resolve(array $refs, \Commerz\Context\CommerceContext $context): array
            {
                $items = $this->inner->resolve($refs, $context);
                $school = SchoolPortalChannelOwner::forChannel($context->channel->value);
                $seller = \Commerz\Identity\SellerRef::of('seller', $school === null ? 'edufy_platform' : 'school_'.$school);
                foreach ($items as $key => $snapshot) {
                    if ($snapshot->sellerRef === null) {
                        $items[$key] = new \Commerz\Ports\Sellables\Data\SellableSnapshot(...array_replace(get_object_vars($snapshot), ['sellerRef' => $seller]));
                    }
                }
                return $items;
            }
        };
    }

    /** Sales persists options on order lines. Capture the purchased entitlement alongside the price. */
    public static function withFrozenPackTerms(\Commerz\Ports\Sellables\Contracts\Sellables $inner): \Commerz\Ports\Sellables\Contracts\Sellables
    {
        return new readonly class($inner) implements \Commerz\Ports\Sellables\Contracts\Sellables {
            public function __construct(private \Commerz\Ports\Sellables\Contracts\Sellables $inner) {}

            public function resolve(\Commerz\Identity\SellableRef $ref, \Commerz\Context\CommerceContext $context): \Commerz\Ports\Sellables\Data\SellableSnapshot
            {
                return $this->freeze($this->inner->resolve($ref, $context));
            }

            public function resolveMany(array $refs, \Commerz\Context\CommerceContext $context): array
            {
                return array_map($this->freeze(...), $this->inner->resolveMany($refs, $context));
            }

            private function freeze(\Commerz\Ports\Sellables\Data\SellableSnapshot $item): \Commerz\Ports\Sellables\Data\SellableSnapshot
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
                return new \Commerz\Ports\Sellables\Data\SellableSnapshot(...array_replace(get_object_vars($item), ['options' => $options]));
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
