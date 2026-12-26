<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentRequest;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Contracts\Segments\ResolvedActorSegment;
use Billing\Contracts\Segments\ServiceContext;
use Billing\Tests\Feature\BilliumPgFixture;
use Billium\Collection\Contracts\CollectionConsentGuard;
use Billium\Collection\Data\CollectionScope;
use Billium\Collection\Data\HostConsentAuthoritySnapshot;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\SellableRef;
use Commerz\Money\Money;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Ports\Stock\Contracts\StockAvailability;
use Commerz\Ports\Stock\Contracts\StockReservations;
use Commerz\Ports\Stock\Internal\UnlimitedStock;
use Commerz\Sellable\SellingPlan;
use Commerz\Subscriptions\Billing\Contracts\BillingSchedule;
use Commerz\Subscriptions\Billing\Enums\BillingCycleStatus;
use Commerz\Subscriptions\Lifecycle\Contracts\SubscriptionContracts;
use Commerz\Subscriptions\Lifecycle\Data\CreateSubscriptionContract;
use Commerz\Subscriptions\Lifecycle\Data\SubscriptionLineInput;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Models\AiCreditPack;
use Marketplace\Infrastructure\Clients\Identity\IdentityPrincipals;
use Marketplace\Infrastructure\Commerz\B2b\B2bHierarchySyncService;
use Marketplace\Presentation\Internal\StorefrontHandlers;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

require_once dirname(__DIR__, 3).'/Billing/tests/Feature/BilliumSchemaGrantsAndRlsTest.php';

final class CommerzTransactionBoundaryTest extends ServiceTestCase
{
    private const string TOKEN = 'storefront-wire-integration-test-credential';

    private string $adminConnection;

    private ContractCatalog $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->adminConnection = DB::getDefaultConnection();
        BilliumPgFixture::install();
        DB::setDefaultConnection('commerce');
        $this->app->call([new CommerzBaseStoresSeeder, 'run']);
    }

    public function test_cart_checkout_quote_request_and_conversion_prepare_admission_before_the_command_transaction(): void
    {
        $buyer = CallContext::uuid();
        $official = CallContext::uuid();
        $school = CallContext::uuid();
        $region = CallContext::uuid();
        $ministry = CallContext::uuid();
        $this->catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $wire = $this->identityClient();
        // Keep the production handler lifetime while substituting the Identity transport.
        $this->app->extend(StorefrontHandlers::class, fn () => new StorefrontHandlers(fn () => new PrincipalClient($wire)));
        $this->app->scoped(IdentityPrincipals::class, fn () => new IdentityPrincipals($wire));
        $settings = $this->createStub(SettingsPort::class);
        $settings->method('explain')->willReturn(['value' => 18, 'source' => ['level' => 'platform']]);
        $this->app->bind(SettingsPort::class, fn () => $settings);
        $segments = $this->createMock(ActorSegmentResolver::class);
        $segments->expects(self::exactly(4))->method('resolve')->willReturnCallback(static function (ActorSegmentRequest $request) use ($buyer) {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame($buyer, $request->actorId);
            $ref = new CanonicalRef(ActorSegment::Parent, $buyer);

            return new ResolvedActorSegment($ref, $ref->toBilliumAccountRef(), TenantKey::platform(), [], ServiceContext::PortalCommerce, ['identity']);
        });
        $this->app->bind(ActorSegmentResolver::class, fn () => $segments);
        $customers = $this->createStub(CustomerDirectory::class);
        $customers->method('find')->willReturnCallback(static fn (CustomerRef $ref) => new CustomerProfile($ref, [], 'buyer@example.test', 'Buyer'));
        $this->app->instance(CustomerDirectory::class, $customers);
        $stock = new UnlimitedStock;
        $this->app->instance(StockAvailability::class, $stock);
        $this->app->instance(StockReservations::class, $stock);
        app(B2bHierarchySyncService::class)->sync(['id' => $ministry, 'name' => 'Ministry'],
            ['id' => $region, 'name' => 'Region', 'ministry_id' => $ministry],
            ['id' => $school, 'name' => 'School', 'ministry_id' => $ministry, 'region_id' => $region], [$buyer], [$official]);
        $pack = AiCreditPack::query()->create(['sku' => 'PACK-'.CallContext::uuid(), 'title' => 'Credits', 'credits_minor' => 100,
            'price_minor' => 500, 'tax_class' => 'standard', 'target_segment' => 'parent_family', 'expires_after_days' => 30, 'is_active' => true]);
        $line = ['sellable_ref' => (string) SellableRef::of('edufy.ai_pack', $pack->getKey()), 'quantity' => 1];
        $address = ['country' => 'RU', 'lines' => ['Billing address']];
        config(['commerce.wire.credentials' => [['caller' => 'platform', 'sha256' => hash('sha256', self::TOKEN),
            'operations' => ['commerce.storefront.cart', 'commerce.storefront.checkout', 'commerce.b2b.quotes.request',
                'commerce.b2b.quotes.approve', 'commerce.b2b.quotes.convert']]]]);
        $this->app->forgetInstance(WireKernel::class);
        $kernel = app(WireKernel::class);
        $depths = [];
        $receiptDepths = [];
        DB::listen(static function (QueryExecuted $query) use (&$receiptDepths): void {
            if (str_starts_with($query->sql, 'INSERT INTO "bil_wire_commands"')) {
                $receiptDepths[] = $query->connection->transactionLevel();
            }
        });
        $previousProbe = (new \ReflectionProperty(WireClient::class, 'insideTransaction'))->getValue();
        WireClient::refuseInsideTransaction(static function () use (&$depths, $previousProbe): bool {
            $depths[] = DB::transactionLevel();

            return $previousProbe !== null && $previousProbe();
        });
        try {
            // Direct WireKernel dispatch starts with no outer tenant frame.
            $cart = $this->dispatch($kernel, 'storefront.cart', 'platform', null, $buyer, ['lines' => [$line], 'billing_address' => $address]);
            $checkout = $this->dispatch($kernel, 'storefront.checkout', 'platform', null, $buyer,
                ['cart_id' => $cart['cart_id'], 'expected_total_minor' => $cart['total_minor']]);
            self::assertCount(1, $checkout['order_ids']);

            // Each B2B HTTP request gets a fresh Laravel scope around the same resident kernel.
            $quote = $this->b2b($kernel, 'request', 'school', $school, $buyer, ['school_id' => $school,
                'lines' => [['line_id' => CallContext::uuid()] + $line], 'billing_address' => $address]);
            $selection = ['school_id' => $school, 'quote_id' => $quote['quote_id']];
            $this->b2b($kernel, 'approve', 'ministry', $ministry, $official, $selection);
            $converted = $this->b2b($kernel, 'convert', 'ministry', $ministry, $official, $selection);
            self::assertStringStartsWith('order:', $converted['order_ref']);
        } finally {
            WireClient::refuseInsideTransaction($previousProbe);
        }
        self::assertSame([0], array_values(array_unique($depths)), 'Every outbound wire call must run before the command transaction.');
        self::assertCount(5, $receiptDepths);
        self::assertGreaterThan(0, min($receiptDepths), 'Every command must record its receipt inside a transaction.');
    }

    public function test_billing_cycle_places_a_renewal_with_consent_from_the_checkout_tenant_frame(): void
    {
        $buyer = CallContext::uuid();
        OwnerRuntimeFixture::seedIdentityUser(DB::connection($this->adminConnection), $buyer, 'Renewing buyer', $buyer.'@example.test');
        $entity = CallContext::uuid();
        $account = 'acct:'.$buyer;
        DB::table('bil_legal_entities')->insert(['id' => $entity, 'owner_type' => 'parent', 'owner_id' => $buyer,
            'entity_kind' => 'individual', 'legal_name' => 'Buyer', 'tax_regime' => 'individual_none', 'status' => 'active_individual']);
        DB::table('bil_billing_profiles')->insert(['id' => CallContext::uuid(), 'legal_entity_id' => $entity,
            'billium_account_ref' => $account, 'contact_email' => 'buyer@example.test']);
        config(['edufy-billing-host.execution.callback_seller' => config('edufy-billing-host.default_seller_ref'),
            'edufy-billing-host.financial_session_authority.actor_ref' => 'renewal-worker',
            'edufy-billing-host.financial_session_authority.directory' => storage_path('no-lease')]);
        $guard = $this->createMock(CollectionConsentGuard::class);
        $guard->expects(self::once())->method('currentAuthority')->with(self::isInstanceOf(CollectionScope::class), $account, 'saved:card')
            ->willReturnCallback(static function (CollectionScope $scope, string $account, string $method) {
                self::assertSame(0, DB::transactionLevel());
                self::assertSame('central', app(TenantRuntime::class)->current()->kind);

                return new HostConsentAuthoritySnapshot($scope->sellerRef, $scope->environment, $account, $method,
                    1, 1, 0, true, null, 'sha256:'.hash('sha256', $method), new DateTimeImmutable);
            });
        $this->app->bind(CollectionConsentGuard::class, fn () => $guard);
        $placementDepths = [];
        DB::listen(static function (QueryExecuted $query) use (&$placementDepths): void {
            if (str_starts_with($query->sql, 'insert into "cmz_subscription_renewal_orders"')) {
                $placementDepths[] = $query->connection->transactionLevel();
            }
        });
        $registry = app(SubscriptionContracts::class);
        $context = app(ContextResolver::class)->resolve();
        $customer = CustomerRef::fromString(CanonicalRef::commerzUserRef($buyer));
        $item = new SellableSnapshot(SellableRef::of('edufy.ai_pack', CallContext::uuid()), 'credits', 'Credits',
            SellableKind::Digital, false, basePrice: Money::ofMinor(500, $context->currency));
        $contract = $registry->create(new CreateSubscriptionContract($context->channel, $context->currency, $customer,
            SellingPlan::recurring('monthly', 'Monthly'), [new SubscriptionLineInput('credits', $item, 1)],
            paymentMethodRef: 'saved:card', originOrderRef: 'order:'.CallContext::uuid(), startedAt: new DateTimeImmutable('-2 months')));
        $schedule = app(BillingSchedule::class);
        [$initial, $renewal] = $schedule->forContract($contract->id);
        self::assertSame(BillingCycleStatus::Billed, $initial->status);
        self::assertSame(2, $renewal->cycleNumber);
        $cycle = $schedule->processCycle($renewal->id);
        self::assertSame(BillingCycleStatus::Billed, $cycle->status);
        self::assertCount(1, $placementDepths);
        self::assertGreaterThan(0, $placementDepths[0]);
        self::assertNotEmpty($cycle->orderRef);
    }

    private function identityClient(): WireClient
    {
        $http = $this->createStub(ClientInterface::class);
        $http->method('request')->willReturnCallback(static function (string $method, string $url, array $options): Response {
            $body = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
            $path = parse_url($url, PHP_URL_PATH);
            if ($path === '/internal/v1/principals/validate') {
                $result = ['account_id' => $body['actor_credential'], 'session_revision' => 1, 'principal_revision' => 1,
                    'expires_at' => now()->addHour()->toAtomString()];
            } else {
                self::assertSame('/internal/v1/principal/resolve', $path);
                $id = $body['payload']['account_ids'][0];
                $result = ['accounts' => [['account_id' => $id, 'exists' => true, 'canonical_id' => $id, 'history_ids' => [],
                    'status' => 'active', 'writable' => true, 'platform_administrator' => false, 'notifiable' => true,
                    'age' => ['years' => 30, 'minor' => false, 'band' => 'adult']]]];
            }

            return new Response(200, [], json_encode(['operation_id' => $body['operation_id'], 'status' => 'done',
                'revision' => null, 'data' => ['result' => $result]], JSON_THROW_ON_ERROR));
        });

        return new WireClient($this->catalog, new OwnerEndpoint('commerce', 'identity', 'https://identity.test', self::TOKEN, true), http: $http);
    }

    private function b2b(WireKernel $kernel, string $verb, string $type, string $id, string $actor, array $payload): array
    {
        return app(TenantRuntime::class)->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('http:request'),
            fn () => $this->dispatch($kernel, 'b2b.quotes.'.$verb, $type, $id, $actor, $payload));
    }

    private function dispatch(WireKernel $kernel, string $purpose, string $type, ?string $id, string $actor, array $payload): array
    {
        $operation = $this->catalog->operation('commerce.'.$purpose);
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['owner' => 'commerce', 'type' => $type, 'id' => $id, 'purpose' => $purpose], actorCredential: $actor);
        $response = $kernel->handle($operation->method, $operation->path, ['authorization' => 'Bearer '.self::TOKEN],
            json_encode($context->envelope($payload, true), JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->status, $purpose.' '.json_encode($response->body));

        return $response->body['data']->result;
    }
}
