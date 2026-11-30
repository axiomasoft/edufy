<?php

declare(strict_types=1);

namespace Marketplace\Presentation\Internal;

use Billing\Contracts\Segments\CanonicalRef;
use Commerz\Catalog\Projection\Contracts\StorefrontProjection;
use Commerz\Catalog\Projection\Data\ListStorefrontProducts;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\{CustomerRef, IdempotencyKey, SellableRef};
use Commerz\Money\Money;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Sales\Carts\Data\{SelectDelivery, SetCartAddress};
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Outbox\Contracts\Outbox;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\{AddCartLine, CartId, CreateCart};
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Edufy\Wire\Client\{CallContext, PrincipalClient};
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\{HandlerRegistry, HandlerResult, OperationRequest};
use Edufy\Wire\WireException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;
use WeakMap;
use Closure;
use Commerz\Context\CommerceContext;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Marketplace\Contracts\Purchase\{PurchaseAdmissionDecision, PurchaseAdmissionPort, PurchaseAdmissionRequest};
use Marketplace\Infrastructure\Commerz\SchoolChannelIsolationGuard;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\{IsolationIdentity, ProfileRef, Purpose, Selection};

final class StorefrontHandlers
{
    private WeakMap $actors;
    private WeakMap $contexts;
    private WeakMap $decisions;
    private ?array $recording = null;
    private ?array $authorized = null;

    public function __construct(private PrincipalClient $principals)
    {
        $this->actors = new WeakMap;
        $this->contexts = new WeakMap;
        $this->decisions = new WeakMap;
    }

    public function __invoke(\Illuminate\Http\Request $request, \Edufy\Wire\Server\WireKernel $kernel): \Illuminate\Http\JsonResponse
    {
        $headers = array_map(static fn (array $values): string => $values[0] ?? '', $request->headers->all());
        $response = $kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());
        return new \Illuminate\Http\JsonResponse($response->body, $response->status, $response->headers);
    }

    public function bind(HandlerRegistry $registry): void
    {
        foreach (['catalog', 'cart', 'checkout', 'orders'] as $verb) {
            $registry->bind('commerce.storefront.'.$verb, fn ($r) => $this->usingDecisions($r, fn () => $this->handle($r, $verb)),
                fn ($r) => $this->authorizeStorefront($r), prepare: fn ($r) => $this->prepareCart($r));
        }
    }

    /** Capture only purchase decisions. Sales still rereads current catalog prices and validates the cart under lock. */
    public static function admissionPort(PurchaseAdmissionPort $inner): PurchaseAdmissionPort
    {
        return new readonly class($inner) implements PurchaseAdmissionPort {
            public function __construct(private PurchaseAdmissionPort $inner) {}
            public function admit(PurchaseAdmissionRequest $request): PurchaseAdmissionDecision
            {
                return app(StorefrontHandlers::class)->decision($this->inner, $request);
            }
        };
    }

    public function decision(PurchaseAdmissionPort $inner, PurchaseAdmissionRequest $request): PurchaseAdmissionDecision
    {
        $key = json_encode($request, JSON_THROW_ON_ERROR);
        if ($this->authorized !== null) {
            return $this->authorized[$key] ?? new PurchaseAdmissionDecision(false, 'purchase_authority_changed');
        }
        $decision = $inner->admit($request);
        if ($this->recording !== null) {
            $this->recording[$key] = $decision;
        }
        return $decision;
    }

    public function prepareDecisions(OperationRequest $request, CommerceContext $context, array $refs): void
    {
        $this->recording = [];
        try {
            app(Sellables::class)->resolveMany($refs, $context);
            $this->decisions[$request] = $this->recording;
        } finally {
            $this->recording = null;
        }
    }

    public function usingDecisions(OperationRequest $request, Closure $work): mixed
    {
        $this->authorized = $this->decisions[$request] ?? null;
        try {
            return $work();
        } finally {
            $this->authorized = null;
        }
    }

    private function inScope(OperationRequest $r, Closure $work): mixed
    {
        $profile = new ProfileRef('laravel-scoped', 1);
        $selection = match ($r->scope['type']) {
            'school' => Selection::tenant(new IsolationIdentity('school', $r->scope['id']), $profile),
            'platform' => Selection::central($profile),
            default => throw new WireException(ErrorCode::Forbidden),
        };
        return app(TenantRuntime::class)->run($selection, new Purpose('marketplace:storefront'), $work);
    }

    private function authorizeStorefront(OperationRequest $r): string
    {
        $actor = $this->authorize($r);
        $this->contexts[$r] = $this->inScope($r, function () use ($r) {
            // The existing school entitlement port authenticates the current HTTP actor header.
            $headers = request()->headers;
            $prior = $headers->get('X-Actor-Credential');
            $headers->set('X-Actor-Credential', $r->actorCredential);
            try {
                return app(ContextResolver::class)->resolve();
            } finally {
                if ($prior === null) {
                    $headers->remove('X-Actor-Credential');
                } else {
                    $headers->set('X-Actor-Credential', $prior);
                }
            }
        });
        return $actor;
    }

    private function prepareCart(OperationRequest $r): void
    {
        $this->inScope($r, function () use ($r) {
            $p = $r->payload;
            $customer = $this->customer($r);
            $base = $this->contexts[$r];
            $groups = isset($p['student_id']) ? [EdufyMarketplaceSellableProvider::studentGroup($p['student_id'])] : [];
            $refs = array_map(static fn ($line) => SellableRef::fromString($line['sellable_ref']), $p['lines'] ?? []);
            if (isset($p['cart_id'])) {
                $cart = app(Carts::class)->find(new CartId($p['cart_id']));
                if ($cart->customer === null || !$customer->equals($cart->customer) || !$cart->channel->equals($base->channel)) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                $groups = $cart->customerGroups;
                foreach ($cart->lines as $line) {
                    $refs[] = $line->sellable;
                }
            }
            $this->prepareDecisions($r, $base->withCustomer($customer, $groups), $refs);
        });
    }

    public function authorize(OperationRequest $r): string
    {
        if ($r->scope['owner'] !== 'commerce' || $r->scope['purpose'] !== substr($r->operation->id, 9)
            || $r->actorCredential === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principal = $this->principals->validate('commerce', new CallContext(CallContext::uuid(), $r->correlationId,
            ['owner' => 'identity', 'type' => 'platform', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $r->actorCredential));
        $id = $principal->facts['account_id'] ?? null;
        if ($principal->denied() || !is_string($id) || !Str::isUuid($id)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        return $this->actors[$r] = $id;
    }

    public function customer(OperationRequest $r): CustomerRef
    {
        $id = $this->actors[$r] ?? $this->authorize($r);
        return CustomerRef::fromString(CanonicalRef::commerzUserRef($id));
    }

    private function handle(OperationRequest $r, string $verb): HandlerResult
    {
        if ($r->scope['owner'] !== 'commerce' || $r->scope['purpose'] !== 'storefront.'.$verb) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (!isset($this->contexts[$r])) {
            if ($verb === 'catalog' && $r->scope['type'] === 'platform') {
                $this->contexts[$r] = $this->inScope($r, fn () => app(ContextResolver::class)->resolve());
            } else {
                $this->authorizeStorefront($r);
            }
        }
        $customer = $verb === 'catalog' ? null : $this->customer($r);
        return $this->inScope($r, function () use ($r, $verb, $customer) {
            $context = $this->contexts[$r];
            $guard = app(SchoolChannelIsolationGuard::class);
            $portal = $r->scope['type'] === 'school' ? $guard->activePortal($context->channel) : null;
            $p = $r->payload;
            if ($verb === 'catalog') {
                $page = app(StorefrontProjection::class)->list(new ListStorefrontProducts($context->channel, $context->locale,
                    first: $p['limit'] ?? 24));
                if ($portal !== null) {
                    foreach ($page->items as $item) {
                        $guard->read('product', $item->product->value, $portal, static fn () => true);
                    }
                }
                $result = ['channel_id' => $context->channel->value, 'items' => array_map(static fn ($product) => [
                    'id' => $product->product->value, 'name' => $product->name, 'handle' => $product->handle,
                    'price_minor' => $product->priceMinMinor, 'currency' => $product->currency,
                ], $page->items)];
            } elseif ($verb === 'orders') {
                $orders = DB::table('cmz_orders')->where(['channel_id' => $context->channel->value, 'customer_ref' => (string) $customer])
                    ->orderByDesc('placed_at')->orderByDesc('id')->limit($p['limit'] ?? 50)
                    ->select(['id', 'number', 'payment_state', 'total_minor', 'currency'])
                    ->selectSub(DB::table('cmz_payments')->select('action_url')->whereColumn('order_id', 'cmz_orders.id')
                        ->whereIn('status', ['requires_action', 'pending'])->orderByDesc('created_at')->limit(1), 'action_url')
                    ->get();
                if ($portal !== null) {
                    foreach ($orders as $order) {
                        $guard->read('order', $order->id, $portal, static fn () => true);
                    }
                }
                $result = ['orders' => $orders->map(static fn ($row) => (array) $row)->all()];
            } else {
                $carts = app(Carts::class);
                $cart = isset($p['cart_id']) ? $carts->find(new CartId($p['cart_id']))
                    : $carts->create(new CreateCart($context->withCustomer($customer, isset($p['student_id'])
                        ? [EdufyMarketplaceSellableProvider::studentGroup($p['student_id'])] : [])));
                if (!$cart->channel->equals($context->channel) || $cart->customer === null || !$customer->equals($cart->customer)) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                if ($verb === 'checkout') {
                    $group = app(Checkout::class)->placeGroup(new PlaceOrder($cart->id,
                        Money::ofMinor($p['expected_total_minor'], $cart->currency), new IdempotencyKey($r->operationId)));
                    if ($portal !== null) {
                        $guard->create('order_group', $portal, static fn () => (object) ['id' => $group->groupId]);
                        foreach ($group->orders as $child) {
                            $guard->create('order', $portal, static fn () => $child);
                        }
                    }
                    $ids = array_map(static fn ($order) => $order->id->value, $group->orders);
                    app(Outbox::class)->record(IntegrationEvent::of('edufy.checkout_payment_requested', 'order_group:'.$group->groupId, ['order_ids' => $ids]));
                    $result = ['order_group_id' => $group->groupId, 'order_ids' => $ids, 'total_minor' => $group->total->amountMinor];
                } else {
                    foreach ($p['lines'] ?? [] as $line) {
                        $cart = $carts->addLine(new AddCartLine($cart->id, SellableRef::fromString($line['sellable_ref']), $line['quantity']));
                    }
                    foreach (['billing_address' => AddressRole::Billing, 'shipping_address' => AddressRole::Shipping] as $field => $role) {
                        if (isset($p[$field])) {
                            $cart = $carts->setAddress(new SetCartAddress($cart->id, $role, new Address(...$p[$field])));
                        }
                    }
                    if (isset($p['delivery_method'])) {
                        $cart = $carts->selectDelivery(new SelectDelivery($cart->id, $p['delivery_method']));
                    }
                    $result = ['cart_id' => $cart->id->value, 'version' => $cart->version, 'total_minor' => $cart->lines === [] ? 0 : $carts->quote($cart->id)->total->amountMinor, 'lines' => array_map(static fn ($l) => [
                        'sellable_ref' => (string) $l->sellable, 'quantity' => $l->quantity,
                    ], $cart->lines)];
                }
            }
            return new HandlerResult(['result' => $result]);
        });
    }
}
