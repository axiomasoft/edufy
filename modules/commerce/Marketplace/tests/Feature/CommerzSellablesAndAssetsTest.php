<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Contracts\Segments\ResolvedActorSegment;
use Billing\Contracts\Segments\ServiceContext;
use Commerz\B2b\Approvals\Contracts\ApprovalFlows;
use Commerz\B2b\Approvals\Data\InitiateApprovalFlow;
use Commerz\B2b\Approvals\Enums\ApprovalStatus;
use Commerz\B2b\BusinessUnits\Contracts\BusinessUnits;
use Commerz\B2b\BusinessUnits\Enums\AssociateRole;
use Commerz\Catalog\Listings\Contracts\Listings;
use Commerz\Catalog\Listings\Data\PublishProduct;
use Commerz\Catalog\Products\Contracts\Products;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\ProductTypes\Contracts\ProductTypes;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Catalog\Variants\Contracts\Variants;
use Commerz\Catalog\Variants\Data\CreateVariant;
use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\SellableRef;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Money;
use Commerz\Ports\Assets\Data\AssetRef;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Quotes\Contracts\QuotePipeline;
use Commerz\Quotes\Data\QuoteInput;
use Commerz\Quotes\Data\QuoteLineInput;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Carts\Exceptions\SellableNotPurchasable;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\ErrorCode;
use Edufy\Wire\Outcome;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Marketplace\Application\Ports\Identity\ConsentRecord;
use Marketplace\Application\Ports\Identity\ConsentType;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Market\Enums\MktListingStatus;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Models\AiCreditPack;
use Marketplace\Domain\Models\TutorPack;
use Marketplace\Infrastructure\Commerz\Assets\VaulterAssetResolver;
use Marketplace\Infrastructure\Commerz\B2b\B2bHierarchySyncService;
use Marketplace\Infrastructure\Commerz\Checkout\PurchaseAdmissionPreCommitGuard;
use Marketplace\Infrastructure\Commerz\Sellables\TariffPlanSellableProvider;
use Marketplace\Tests\Support\IdentityWorld;
use Psr\Http\Message\RequestInterface;

final class CommerzSellablesAndAssetsTest extends ServiceTestCase
{
    public function test_real_registry_quotes_edufy_sellables_and_a_physical_variant(): void
    {
        $plan = (string) Str::uuid7();
        $this->app->instance(TariffPlanSellableProvider::CATALOG,
            static fn (array $ids): array => in_array($plan, $ids, true) ? [$plan => [
                'sku' => 'PARENT-PLAN', 'name' => 'Parent plan', 'price_minor' => 10000, 'currency' => 'RUB', 'tax_class' => null,
            ]] : [],
        );
        [$listing, $context] = $this->listing();
        $segment = new CanonicalRef(ActorSegment::Parent, explode('/', $context->customer->id)[0]);
        $segments = $this->createStub(ActorSegmentResolver::class);
        $segments->method('resolve')->willReturn(new ResolvedActorSegment(
            $segment, $segment->toBilliumAccountRef(), TenantKey::platform(), [], ServiceContext::PortalCommerce, ['test_identity'],
        ));
        $this->app->instance(ActorSegmentResolver::class, $segments);

        $ai = AiCreditPack::query()->create([
            'sku' => 'AI-'.Str::uuid7(), 'title' => 'Family credits', 'credits_minor' => 1000,
            'price_minor' => 15000, 'tax_class' => 'vat-20', 'target_segment' => 'parent_family', 'expires_after_days' => 30,
        ]);
        $tutor = TutorPack::query()->create([
            'sku' => 'TUTOR-'.Str::uuid7(), 'title' => 'Four tutor hours', 'tutor_profile_id' => (string) Str::uuid7(),
            'seconds_total' => 14400, 'price_minor' => 40000, 'step_quantity' => 4, 'tax_class' => 'vat-20',
        ]);
        $label = LocalizedText::of('ru', 'Physical workbook');
        $type = app(ProductTypes::class)->create(new CreateProductType('type-'.Str::lower(Str::random(10)), $label));
        $product = app(Products::class)->create(new CreateProduct($type->id, 'workbook-'.Str::lower(Str::random(10)), $label));
        $variant = app(Variants::class)->create(new CreateVariant($product->id, 'BOOK-'.Str::uuid7(), weightGrams: 250));
        app(Listings::class)->publish(new PublishProduct($product->id, $context->channel));

        $refs = [
            SellableRef::of('edufy.tariff_plan', $plan),
            SellableRef::of('edufy.ai_pack', $ai->id),
            $listing,
            SellableRef::of('edufy.tutor_pack', $tutor->id),
            SellableRef::of('variant', $variant->id->value),
        ];
        $resolved = app(Sellables::class)->resolveMany($refs, $context);
        self::assertSame(array_map(static fn (SellableRef $ref): string => (string) $ref, $refs), array_keys($resolved));
        self::assertSame('Family credits', $resolved[(string) $refs[1]]->name);
        self::assertSame(1000, $resolved[(string) $refs[1]]->attributes['credits_minor']);
        self::assertSame(4, $resolved[(string) $refs[3]]->quantityStepPolicy->step);

        foreach (array_slice($resolved, 0, 4) as $sellable) {
            self::assertTrue($sellable->purchasable);
            self::assertNotSame('', $sellable->sku);
            self::assertNotSame('', $sellable->name);
            self::assertSame('seller', $sellable->sellerRef->type);
            self::assertFalse($sellable->requiresShipping);
        }
        $physical = $resolved[(string) $refs[4]];
        self::assertSame(SellableKind::Physical, $physical->kind);
        self::assertTrue($physical->requiresShipping);
        $quote = app(QuotePipeline::class)->run(new QuoteInput($context, [
            new QuoteLineInput('tariff', $resolved[(string) $refs[0]], 1),
            new QuoteLineInput('credits', $resolved[(string) $refs[1]], 1),
            new QuoteLineInput('listing', $resolved[(string) $refs[2]], 1),
            new QuoteLineInput('tutor', $resolved[(string) $refs[3]], 4),
            new QuoteLineInput('workbook', $physical, 1, Money::of('100.00', 'RUB')),
        ]));
        self::assertCount(5, $quote->lines);
    }

    public function test_legal_parent_checkout_persists_an_order(): void
    {
        [$listing, $context] = $this->listing();
        $command = $this->cart($listing, $context);
        $checkout = app(Checkout::class);
        self::assertInstanceOf(PurchaseAdmissionPreCommitGuard::class, $checkout);
        $order = $checkout->place($command);
        self::assertCount(1, $order->lines);
        self::assertSame((string) $listing, (string) $order->lines[0]->sellable);
    }

    public function test_s16_denies_minors_strangers_config_fallback_and_revoked_consent(): void
    {
        [$listing, $context, $world, $parent, $student, $consentKey] = $this->listing();
        $sellables = app(Sellables::class);
        $stranger = (string) Str::uuid7();
        $world->users[$stranger] = '1980-01-01';

        self::assertFalse($sellables->resolve($listing, $context->withCustomer(CustomerRef::of('edufy', $student)))->purchasable);
        self::assertFalse($sellables->resolve($listing, $context->withCustomer(CustomerRef::of('edufy.family', $stranger.'/'.$student)))->purchasable);
        $this->settings('config');
        self::assertFalse($sellables->resolve($listing, $context)->purchasable);
        $this->settings('platform');

        $command = $this->cart($listing, $context);
        unset($world->consents[$consentKey]);
        self::assertFalse($sellables->resolve($listing, $context)->purchasable);
        $this->assertThrows(fn () => app(Checkout::class)->place($command), SellableNotPurchasable::class);
        self::assertFalse(DB::table('cmz_orders')->where('cart_id', $command->cart->value)->exists());
    }

    public function test_b2b_mirrors_the_school_path_associates_and_approval_flow(): void
    {
        $this->installCommerzSchema();
        $ministry = ['id' => (string) Str::uuid7(), 'name' => 'Ministry'];
        $region = ['id' => (string) Str::uuid7(), 'name' => 'Region', 'ministry_id' => $ministry['id']];
        $school = ['id' => (string) Str::uuid7(), 'name' => 'School', 'ministry_id' => $ministry['id'], 'region_id' => $region['id']];
        $director = (string) Str::uuid7();
        $official = (string) Str::uuid7();
        $sync = app(B2bHierarchySyncService::class);
        $unit = $sync->sync($ministry, $region, $school, [$director], [$official]);
        $units = app(BusinessUnits::class);
        self::assertSame(['Ministry', 'Region'], array_column($units->ancestors($unit->id), 'name'));
        self::assertLessThanOrEqual(10, $unit->depth);
        self::assertEquals($unit->id, $sync->sync($ministry, $region, $school, [$director], [$official])->id);
        $buyer = CustomerRef::of('edufy', $director);
        self::assertSame(AssociateRole::Buyer, $units->resolveAssociate($unit->id, $buyer)->role);
        self::assertSame(AssociateRole::Approver, $units->resolveAssociate($unit->id, CustomerRef::of('edufy', $official))->role);

        $flows = app(ApprovalFlows::class);
        self::assertCount(1, $flows->rulesFor($unit->id));
        $flow = $flows->initiate(new InitiateApprovalFlow($unit->id, $buyer, 'procurement:'.Str::uuid7(), Money::of('1000', 'RUB')));
        self::assertSame(ApprovalStatus::Pending, $flow->status);
    }

    public function test_s13_asset_adapter_and_wire_client_each_refuse_network_inside_sql(): void
    {
        $operation = VaulterAssetResolver::OPERATION;
        $catalog = new ContractCatalog(dirname(__DIR__, 5).'/contracts');
        $example = json_decode(json_encode($catalog->operation($operation)->examples['response'], JSON_THROW_ON_ERROR),
            true, flags: JSON_THROW_ON_ERROR);
        $result = $example['data']['result'];
        $result['expires_at'] = (new DateTimeImmutable('+60 seconds'))->format(DATE_ATOM);
        $asset = AssetRef::of('vaulter', $result['node_id'].'/'.$result['revision_id']);
        $scope = [
            'store_id' => (string) Str::uuid7(), 'channel_id' => (string) Str::uuid7(),
            'scope_type' => 'school', 'scope_id' => (string) Str::uuid7(), 'credential' => 'test-actor-credential',
        ];
        $mock = new MockHandler([static function (RequestInterface $request) use ($result, $example, $scope): Response {
            self::assertSame('/internal/v1/commerce-assets/issue-read-grant', $request->getUri()->getPath());
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($scope['store_id'], $body['payload']['store_id']);
            self::assertSame(120, $body['payload']['ttl_seconds']);

            return new Response(200, [], json_encode(array_replace($example, [
                'operation_id' => $body['operation_id'], 'data' => ['result' => $result],
            ]), JSON_THROW_ON_ERROR));
        }]);
        $history = [];
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $wire = new WireClient($catalog, new OwnerEndpoint('commerce', 'files', 'http://localhost', str_repeat('x', 32), testing: true),
            http: new Client(['handler' => $stack]));
        $resolver = new VaulterAssetResolver($wire, static fn (): array => $scope);
        self::assertSame($result['stream_url'], $resolver->resolve($asset)?->url);
        self::assertCount(1, $history);

        $this->assertThrows(fn () => DB::transaction(fn () => $resolver->resolve($asset)), LogicException::class);
        self::assertCount(1, $history);
        $failure = DB::transaction(fn () => $wire->call($operation, [
            'asset_node_id' => $result['node_id'], 'store_id' => $scope['store_id'], 'channel_id' => $scope['channel_id'], 'ttl_seconds' => 120,
        ], new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'school', 'owner' => 'files', 'id' => $scope['scope_id'], 'purpose' => 'commerce_assets.issue_read_grant',
        ], $scope['credential'])));
        self::assertSame(ErrorCode::Unavailable, $failure->error);
        self::assertSame(Outcome::NotApplied, $failure->outcome);
        self::assertSame([['reason' => 'wire.in_transaction']], $failure->details);
        self::assertCount(1, $history);
    }

    private function listing(): array
    {
        $this->installCommerzSchema();
        $this->app->call([new CommerzBaseStoresSeeder, 'run']);
        $this->settings('platform');
        $world = IdentityWorld::bind();
        $parent = (string) Str::uuid7();
        $student = (string) Str::uuid7();
        $world->users[$parent] = '1980-01-01';
        $world->users[$student] = now()->subYears(12)->toDateString();
        $world->links[] = [$parent, $student];
        $listing = MktListing::factory()->create([
            'kind' => 'live', 'status' => MktListingStatus::Published->value,
            'price' => '1200.00', 'age_from' => 6, 'age_to' => 17,
        ]);
        $consent = ConsentType::MarketplaceLiveParticipation->value;
        $key = implode('|', [$student, $consent, 'mkt_listings', $listing->id]);
        $world->consents[$key] = new ConsentRecord((string) Str::uuid7(), $parent, $student, $consent, null, 'v1', true, now()->toAtomString());
        $customer = CustomerRef::of('edufy.family', $parent.'/'.$student);
        $customers = $this->createStub(CustomerDirectory::class);
        $customers->method('find')->willReturn(new CustomerProfile($customer, [], 'buyer@example.test', 'Buyer'));
        $this->app->instance(CustomerDirectory::class, $customers);
        $context = app(ContextResolver::class)->resolve()->withCustomer($customer);

        return [SellableRef::of('edufy.listing', $listing->id), $context, $world, $parent, $student, $key];
    }

    private function settings(string $source): void
    {
        $settings = $this->createStub(SettingsPort::class);
        $settings->method('explain')->willReturn([
            'value' => 18, 'source' => ['level' => $source],
        ]);
        $this->app->instance(SettingsPort::class, $settings);
    }

    private function installCommerzSchema(): void
    {
        if (DB::scalar("SELECT to_regclass('commerce.mkt_school_portals')") === null) {
            $migration = require dirname(__DIR__, 2).'/database/migrations/2026_12_05_000100_install_commerz_schema_and_school_portals.php';
            $migration->up();
        }
    }

    private function cart(SellableRef $listing, CommerceContext $context): PlaceOrder
    {
        $carts = app(Carts::class);
        $cart = $carts->create(new CreateCart($context));
        $carts->addLine(new AddCartLine($cart->id, $listing, 1));
        $carts->setAddress(new SetCartAddress($cart->id, AddressRole::Billing, new Address('RU', lines: ['Test address'])));

        return new PlaceOrder($cart->id, $carts->quote($cart->id)->total);
    }
}
