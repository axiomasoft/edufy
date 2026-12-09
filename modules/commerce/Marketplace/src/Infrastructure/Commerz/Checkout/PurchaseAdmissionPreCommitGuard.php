<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\Checkout;

use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Enums\CartState;
use Commerz\Sales\Carts\Exceptions\SellableNotPurchasable;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlacedOrderGroup;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Orders\Data\OrderView;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;

final readonly class PurchaseAdmissionPreCommitGuard implements Checkout
{
    public function __construct(
        private Checkout $checkout,
        private Carts $carts,
        private PurchaseAdmissionPort $purchaseAdmission,
    ) {}

    public function place(PlaceOrder $command): OrderView
    {
        $this->assertAdmitted($command);

        return $this->checkout->place($command);
    }

    public function placeGroup(PlaceOrder $command): PlacedOrderGroup
    {
        $this->assertAdmitted($command);

        return $this->checkout->placeGroup($command);
    }

    private function assertAdmitted(PlaceOrder $command): void
    {
        $cart = $this->carts->find($command->cart);
        if ($cart->state === CartState::Converted) {
            return; // Commerz owns the replay of an order that is already committed.
        }

        // Identity owns consent. Re-read it before Commerz prepares the quote and opens its placement transaction.
        foreach ($cart->lines as $line) {
            if ($line->sellable->type !== EdufyMarketplaceSellableProvider::KEY) {
                continue;
            }

            $decision = $this->purchaseAdmission->admit(EdufyMarketplaceSellableProvider::request(
                $line->sellable, $cart->customer, $cart->customerGroups,
            ));
            if (! $decision->allowed) {
                throw new SellableNotPurchasable($line->sellable, $decision->reason);
            }
        }
    }
}
