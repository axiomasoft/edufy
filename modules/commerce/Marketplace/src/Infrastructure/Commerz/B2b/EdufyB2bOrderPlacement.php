<?php

declare(strict_types=1);

namespace Marketplace\Infrastructure\Commerz\B2b;

use Commerz\B2b\Quotes\Contracts\OrderPlacementPort;
use Commerz\B2b\Quotes\Data\PlacedB2bOrder;
use Commerz\B2b\Quotes\Data\PlaceLockedQuoteOrder;
use Commerz\Identity\IdempotencyKey;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\EnterCode;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;

final readonly class EdufyB2bOrderPlacement implements OrderPlacementPort
{
    public function __construct(private Carts $carts, private Checkout $checkout) {}

    /** Sales placement runs inside the negotiated-price scope. The committed b2b.quote_converted starts the invoice at Tx0. */
    public function placeLockedQuote(PlaceLockedQuoteOrder $request): PlacedB2bOrder
    {
        $cart = $this->carts->create(new CreateCart($request->context, $request->actor));
        foreach ($request->lines as $line) {
            $this->carts->addLine(new AddCartLine($cart->id, $line->sellable->ref, $line->quantity));
        }
        foreach ($request->codes as $code) {
            $this->carts->enterCode(new EnterCode($cart->id, $code));
        }
        if ($request->shippingAddress !== null) {
            $this->carts->setAddress(new SetCartAddress($cart->id, AddressRole::Shipping, $request->shippingAddress));
        }
        if ($request->billingAddress !== null) {
            $this->carts->setAddress(new SetCartAddress($cart->id, AddressRole::Billing, $request->billingAddress));
        }
        if ($request->deliveryMethod !== null) {
            $this->carts->selectDelivery(new SelectDelivery($cart->id, $request->deliveryMethod));
        }
        $order = $this->checkout->place(new PlaceOrder($cart->id, $request->lockedTotals->total,
            new IdempotencyKey('b2b:'.$request->negotiatedQuoteId->value), $request->actor));

        return new PlacedB2bOrder('order:'.$order->id->value, $order->number, $order->total, $request->paymentSchedule?->finalDueAt);
    }
}
