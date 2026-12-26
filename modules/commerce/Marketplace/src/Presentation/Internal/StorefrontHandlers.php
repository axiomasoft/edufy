<?php

declare(strict_types=1);

namespace Marketplace\Presentation\Internal;

use Billing\Contracts\Segments\CanonicalRef;
use Closure;
use Commerz\Catalog\Projection\Contracts\StorefrontProjection;
use Commerz\Catalog\Projection\Data\ListStorefrontProducts;
use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\IdempotencyKey;
use Commerz\Identity\SellableRef;
use Commerz\Money\Money;
use Commerz\Outbox\Contracts\Outbox;
use Commerz\Outbox\Data\IntegrationEvent;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CartId;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SelectDelivery;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\HandlerResult;
use Edufy\Wire\Server\OperationRequest;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\WireException;
use Fiber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Marketplace\Contracts\Purchase\PurchaseAdmissionDecision;
use Marketplace\Contracts\Purchase\PurchaseAdmissionPort;
use Marketplace\Contracts\Purchase\PurchaseAdmissionRequest;
use Marketplace\Infrastructure\Commerz\EdufyCommerceContextResolver;
use Marketplace\Infrastructure\Commerz\SchoolChannelIsolationGuard;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use WeakMap;

final class StorefrontHandlers
{
    /** @var WeakMap<OperationRequest, string> */
    private WeakMap $actors;

    /** @var WeakMap<OperationRequest, CommerceContext> */
    private WeakMap $contexts;

    /** @var WeakMap<OperationRequest, array<string, PurchaseAdmissionDecision>> */
    private WeakMap $decisions;

    /** @var WeakMap<object, array{OperationRequest, bool}> Request and recording mode for each executing fiber. */
    private WeakMap $active;

    /** @param Closure(): PrincipalClient $principals */
    public function __construct(private Closure $principals)
    {
        $this->actors = new WeakMap;
        $this->contexts = new WeakMap;
        $this->decisions = new WeakMap;
        $this->active = new WeakMap;
    }

    public function __invoke(Request $request, WireKernel $kernel): JsonResponse
    {
        $headers = array_map(static fn (array $values): string => $values[0] ?? '', $request->headers->all());
        $response = $kernel->handle($request->method(), $request->getPathInfo(), $headers, $request->getContent());

        return new JsonResponse($response->body, $response->status, $response->headers);
    }

    public function bind(HandlerRegistry $registry): void
    {
        foreach (['catalog', 'cart', 'checkout', 'orders'] as $verb) {
            $registry->bind('commerce.storefront.'.$verb, fn ($r) => $this->usingDecisions($r, fn () => $this->handle($r, $verb)),
                fn ($r) => $this->actors[$r], prepare: fn ($r) => $this->prepareCart($r), scope: $this->inScope(...));
        }
    }

    /** Capture only purchase decisions. Sales still rereads current catalog prices and validates the cart under lock. */
    public static function admissionPort(PurchaseAdmissionPort $inner): PurchaseAdmissionPort
    {
        return new readonly class($inner) implements PurchaseAdmissionPort
        {
            public function __construct(private PurchaseAdmissionPort $inner) {}

            public function admit(PurchaseAdmissionRequest $request): PurchaseAdmissionDecision
            {
                return app(StorefrontHandlers::class)->decision($this->inner, $request);
            }
        };
    }

    public function decision(PurchaseAdmissionPort $inner, PurchaseAdmissionRequest $request): PurchaseAdmissionDecision
    {
        $active = $this->active[Fiber::getCurrent() ?? $this] ?? null;
        if ($active === null || ! $active[0]->operation->isCommand()) {
            return $inner->admit($request);
        }

        [$operation, $recording] = $active;
        $key = json_encode($request, JSON_THROW_ON_ERROR);
        if ($recording) {
            return $this->decisions[$operation][$key] = $inner->admit($request);
        }

        return $this->decisions[$operation][$key] ?? new PurchaseAdmissionDecision(false, 'purchase_authority_changed');
    }

    public function prepareDecisions(OperationRequest $request, CommerceContext $context, array $refs): void
    {
        $this->decisions[$request] = [];
        $this->usingDecisions($request, fn () => app(Sellables::class)->resolveMany($refs, $context), recording: true);
    }

    public function usingDecisions(OperationRequest $request, Closure $work, bool $recording = false): mixed
    {
        $lane = Fiber::getCurrent() ?? $this;
        $previous = $this->active[$lane] ?? null;
        $this->active[$lane] = [$request, $recording];
        try {
            return $work();
        } finally {
            if ($previous === null) {
                unset($this->active[$lane]);
            } else {
                $this->active[$lane] = $previous;
            }
        }
    }

    private function inScope(OperationRequest $r, Closure $work): mixed
    {
        if ($r->scope['owner'] !== 'commerce' || $r->scope['purpose'] !== substr($r->operation->id, 9)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $publicCatalog = $r->operation->id === 'commerce.storefront.catalog' && $r->scope['type'] === 'platform';
        $publicSchool = $r->caller->service === 'public';
        if ($publicSchool && ($r->operation->id !== 'commerce.storefront.catalog' || $r->scope['type'] !== 'school'
            || ! Str::isUuid($r->scope['id'] ?? '') || $r->actorCredential !== null)) {
            throw new WireException(ErrorCode::Forbidden);
        }
        if (! $publicCatalog && ! $publicSchool) {
            $this->authorize($r);
        }

        $profile = new ProfileRef('laravel-scoped', 1);
        $selection = match ($r->scope['type']) {
            'school' => Selection::tenant(new IsolationIdentity('school', $r->scope['id']), $profile),
            'platform' => Selection::central($profile),
            default => throw new WireException(ErrorCode::Forbidden),
        };

        return app(TenantRuntime::class)->run($selection, new Purpose('marketplace:storefront'), function () use ($r, $publicCatalog, $publicSchool, $work) {
            try {
                $this->contexts[$r] = match (true) {
                    $publicSchool => app(EdufyCommerceContextResolver::class)->resolvePublicSchoolPortal(),
                    $publicCatalog => app(ContextResolver::class)->resolve(),
                    default => $this->authorizedContext($r),
                };
            } catch (HttpExceptionInterface $error) {
                if ($publicSchool && $error->getStatusCode() === 403) {
                    throw new WireException(ErrorCode::Forbidden);
                }
                throw $error;
            }

            return $work();
        });
    }

    private function authorizedContext(OperationRequest $r): CommerceContext
    {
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
    }

    private function prepareCart(OperationRequest $r): void
    {
        $p = $r->payload;
        $customer = $this->customer($r);
        $base = $this->contexts[$r];
        $groups = isset($p['student_id']) ? [EdufyMarketplaceSellableProvider::studentGroup($p['student_id'])] : [];
        $refs = array_map(static fn ($line) => SellableRef::fromString($line['sellable_ref']), $p['lines'] ?? []);
        if (isset($p['cart_id'])) {
            $cart = app(Carts::class)->find(new CartId($p['cart_id']));
            if ($cart->customer === null || ! $customer->equals($cart->customer) || ! $cart->channel->equals($base->channel)) {
                throw new WireException(ErrorCode::Forbidden);
            }
            $groups = $cart->customerGroups;
            foreach ($cart->lines as $line) {
                $refs[] = $line->sellable;
            }
        }
        $this->prepareDecisions($r, $base->withCustomer($customer, $groups), $refs);
    }

    public function authorize(OperationRequest $r): string
    {
        if ($r->scope['owner'] !== 'commerce' || $r->scope['purpose'] !== substr($r->operation->id, 9)
            || $r->actorCredential === null) {
            throw new WireException(ErrorCode::Forbidden);
        }
        $principal = ($this->principals)()->validate('commerce', new CallContext(CallContext::uuid(), $r->correlationId,
            ['owner' => 'identity', 'type' => 'platform', 'id' => null, 'purpose' => 'principals.validate'],
            actorCredential: $r->actorCredential));
        $id = $principal->facts['account_id'] ?? null;
        if ($principal->denied() || ! is_string($id) || ! Str::isUuid($id)) {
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
        $customer = $verb === 'catalog' ? null : $this->customer($r);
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
            if (! $cart->channel->equals($context->channel) || $cart->customer === null || ! $customer->equals($cart->customer)) {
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
    }
}
