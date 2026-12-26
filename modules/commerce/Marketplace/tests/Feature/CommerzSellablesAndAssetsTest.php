<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\ActorSegmentRequest;
use Billing\Contracts\Segments\ActorSegmentResolver;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Contracts\Segments\ResolvedActorSegment;
use Billing\Contracts\Segments\ServiceContext;
use Billing\Tests\Support\CommercePgFixture;
use Commerz\B2b\Approvals\Contracts\ApprovalFlows;
use Commerz\B2b\Approvals\Data\ApproveFlow;
use Commerz\B2b\Approvals\Data\InitiateApprovalFlow;
use Commerz\B2b\Approvals\Enums\ApprovalStatus;
use Commerz\B2b\BusinessUnits\Contracts\BusinessUnits;
use Commerz\B2b\BusinessUnits\Data\AssignAssociate;
use Commerz\B2b\BusinessUnits\Enums\AssociateRole;
use Commerz\B2b\BusinessUnits\Exceptions\AssociateNotFound;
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
use Commerz\Ports\Sellables\Exceptions\SellableUnavailable;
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
use Edufy\Testing\OwnerRuntimeFixture;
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
use Marketplace\Domain\Market\Models\MktAuthorProfile;
use Marketplace\Domain\Market\Models\MktListing;
use Marketplace\Domain\Models\AiCreditPack;
use Marketplace\Domain\Models\TutorPack;
use Marketplace\Infrastructure\Commerz\Assets\VaulterAssetResolver;
use Marketplace\Infrastructure\Commerz\B2b\B2bHierarchySyncService;
use Marketplace\Infrastructure\Commerz\Checkout\PurchaseAdmissionPreCommitGuard;
use Marketplace\Infrastructure\Commerz\Sellables\EdufyMarketplaceSellableProvider;
use Marketplace\Tests\Support\IdentityWorld;
use Psr\Http\Message\RequestInterface;
use Tariffler\Core\CoreSchemaSets;
use Tariffler\Core\Storage\CatalogStore;

final class CommerzSellablesAndAssetsTest extends ServiceTestCase
{
    public function test_real_registry_quotes_edufy_sellables_and_a_physical_variant(): void
    {
        [$plan, $draft] = $this->tariffVersions();
        [$listing, $context, , $parent, $student] = $this->listing();
        $tariff = SellableRef::of('edufy.tariff_plan', $plan);
        $this->assertThrows(
            fn () => app(Sellables::class)->resolve(SellableRef::of('edufy.tariff_plan', $draft), $context),
            SellableUnavailable::class,
        );
        $unpriced = app(Sellables::class)->resolve($tariff, $context);
        self::assertSame('Parent', $unpriced->name);
        self::assertFalse($unpriced->purchasable);
        config(['billing.tariff_prices.'.$plan => ['price_minor' => 10000]]);

        $segment = new CanonicalRef(ActorSegment::Parent, $parent);
        $segments = $this->createMock(ActorSegmentResolver::class);
        $segments->expects(self::once())->method('resolve')->with(self::callback(
            static fn (ActorSegmentRequest $request): bool => $request->actorId === $parent && $request->studentId === $student,
        ))->willReturn(new ResolvedActorSegment(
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
            $tariff,
            SellableRef::of('edufy.ai_pack', $ai->id),
            $listing,
            SellableRef::of('edufy.tutor_pack', $tutor->id),
            SellableRef::of('variant', $variant->id->value),
        ];
        $resolved = app(Sellables::class)->resolveMany($refs, $context);
        self::assertSame(array_map(static fn (SellableRef $ref): string => (string) $ref, $refs), array_keys($resolved));
        self::assertSame('b2c_parent-v1', $resolved[(string) $tariff]->sku);
        self::assertSame(10000, $resolved[(string) $tariff]->basePrice->amountMinor);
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
        self::assertSame((string) $context->customer, (string) $order->customer);
        self::assertSame($context->customerGroups, $order->customerGroups);
    }

    public function test_s16_denies_minors_strangers_config_fallback_and_revoked_consent(): void
    {
        [$listing, $context, $world, $parent, $student, $consentKey] = $this->listing();
        $sellables = app(Sellables::class);
        $stranger = (string) Str::uuid7();
        $world->users[$stranger] = '1980-01-01';

        self::assertFalse($sellables->resolve($listing, $context->withCustomer($context->customer))->purchasable);
        self::assertFalse($sellables->resolve($listing, $context->withCustomer(
            CustomerRef::fromString(CanonicalRef::commerzUserRef($stranger)), $context->customerGroups,
        ))->purchasable);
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
        $buyer = CustomerRef::fromString(CanonicalRef::commerzUserRef($director));
        $approver = CustomerRef::fromString(CanonicalRef::commerzUserRef($official));
        $legacyBuyer = CustomerRef::of('edufy', $director);
        $units->assignAssociate(new AssignAssociate($unit->id, $legacyBuyer, AssociateRole::Buyer));
        self::assertEquals($unit->id, $sync->sync($ministry, $region, $school, [(string) $buyer], [(string) $approver])->id);
        self::assertSame(AssociateRole::Buyer, $units->resolveAssociate($unit->id, $buyer)->role);
        self::assertSame(AssociateRole::Approver, $units->resolveAssociate($unit->id, $approver)->role);
        self::assertNull($units->resolveAssociate($unit->id, $legacyBuyer));

        $flows = app(ApprovalFlows::class);
        self::assertCount(1, $flows->rulesFor($unit->id));
        $flow = $flows->initiate(new InitiateApprovalFlow($unit->id, $buyer, 'procurement:'.Str::uuid7(), Money::of('1000', 'RUB')));
        self::assertSame(ApprovalStatus::Pending, $flow->status);
    }

    public function test_b2b_school_transfer_revokes_previous_ministry_approval_authority(): void
    {
        $this->installCommerzSchema();
        $ministry = ['id' => (string) Str::uuid7(), 'name' => 'Previous ministry'];
        $region = ['id' => (string) Str::uuid7(), 'name' => 'Previous region', 'ministry_id' => $ministry['id']];
        $school = ['id' => (string) Str::uuid7(), 'name' => 'School', 'ministry_id' => $ministry['id'], 'region_id' => $region['id']];
        $buyer = CustomerRef::fromString(CanonicalRef::commerzUserRef((string) Str::uuid7()));
        $approver = CustomerRef::fromString(CanonicalRef::commerzUserRef((string) Str::uuid7()));
        $sync = app(B2bHierarchySyncService::class);
        $units = app(BusinessUnits::class);
        $flows = app(ApprovalFlows::class);
        $unit = $sync->sync($ministry, $region, $school, [(string) $buyer], [(string) $approver]);
        self::assertSame(AssociateRole::Approver, $units->resolveAssociate($unit->id, $approver)->role);
        $flow = $flows->initiate(new InitiateApprovalFlow($unit->id, $buyer, 'procurement:'.Str::uuid7(), Money::of('1000', 'RUB')));

        $nextMinistry = ['id' => (string) Str::uuid7(), 'name' => 'Next ministry'];
        $nextRegion = ['id' => (string) Str::uuid7(), 'name' => 'Next region', 'ministry_id' => $nextMinistry['id']];
        $nextSchool = array_replace($school, ['ministry_id' => $nextMinistry['id'], 'region_id' => $nextRegion['id']]);
        $nextApprover = CustomerRef::fromString(CanonicalRef::commerzUserRef((string) Str::uuid7()));
        $transferred = $sync->sync($nextMinistry, $nextRegion, $nextSchool, [(string) $buyer], [(string) $nextApprover]);

        self::assertEquals($unit->id, $transferred->id);
        self::assertSame(['Next ministry', 'Next region'], array_column($units->ancestors($unit->id), 'name'));
        self::assertSame($transferred->rootId->value, $flows->rulesFor($unit->id)[0]->businessUnitId->value);
        self::assertNull($units->resolveAssociate($unit->id, $approver));
        $this->assertThrows(fn () => $flows->approve(new ApproveFlow($flow->id, $approver)), AssociateNotFound::class);
        self::assertSame(ApprovalStatus::Approved, $flows->approve(new ApproveFlow($flow->id, $nextApprover))->status);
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
        if (DB::scalar("SELECT to_regclass('commerce.mkt_listings')") === null) {
            $migrations = dirname(__DIR__, 2).'/database/migrations/';
            foreach (['2026_09_21_150010_create_mkt_author_profiles_table.php', '2026_09_21_150020_create_mkt_listings_table.php'] as $file) {
                (require $migrations.$file)->up();
            }
        }
        $this->app->call([new CommerzBaseStoresSeeder, 'run']);
        $this->settings('platform');
        $world = IdentityWorld::bind();
        $parent = (string) Str::uuid7();
        $student = (string) Str::uuid7();
        $world->users[$parent] = '1980-01-01';
        $world->users[$student] = now()->subYears(12)->toDateString();
        $world->links[] = [$parent, $student];
        $authorUserId = (string) Str::uuid7();
        $hasK1 = DB::connection('pgsql')->scalar("SELECT to_regprocedure('identity.assert_canonical_reference_v1(uuid)')") !== null;
        if ($hasK1) {
            CommercePgFixture::install(schemaInstalled: true);
            OwnerRuntimeFixture::seedIdentityUser(DB::connection('pgsql'), $authorUserId, 'Listing Author', $authorUserId.'@example.test', onConflictDoNothing: true);
            DB::setDefaultConnection('commerce');
            config(['tariffler.connection' => 'commerce']);
            $this->beforeApplicationDestroyed(static fn () => DB::setDefaultConnection('pgsql'));
        } elseif (DB::connection('pgsql')->scalar("SELECT to_regclass('identity.users')") !== null) {
            OwnerRuntimeFixture::seedIdentityUser(DB::connection('pgsql'), $authorUserId, 'Listing Author', $authorUserId.'@example.test', onConflictDoNothing: true);
        }
        $author = MktAuthorProfile::factory()->create(['user_id' => $authorUserId]);
        $listing = MktListing::factory()->create([
            'author_profile_id' => $author->id,
            'kind' => 'live', 'status' => MktListingStatus::Published->value,
            'price' => '1200.00', 'age_from' => 6, 'age_to' => 17,
        ]);
        $consent = ConsentType::MarketplaceLiveParticipation->value;
        $key = implode('|', [$student, $consent, 'mkt_listings', $listing->id]);
        $world->consents[$key] = new ConsentRecord((string) Str::uuid7(), $parent, $student, $consent, null, 'v1', true, now()->toAtomString());
        $customer = CustomerRef::fromString((new CanonicalRef(ActorSegment::Parent, $parent))->toCommerzCustomerRef());
        $customers = $this->createStub(CustomerDirectory::class);
        $customers->method('find')->willReturn(new CustomerProfile($customer, [], 'buyer@example.test', 'Buyer'));
        $this->app->instance(CustomerDirectory::class, $customers);
        $context = app(ContextResolver::class)->resolve()->withCustomer($customer, [EdufyMarketplaceSellableProvider::studentGroup($student)]);

        return [SellableRef::of('edufy.listing', $listing->id), $context, $world, $parent, $student, $key];
    }

    /** @return array{string, string} Published and draft version UUIDs */
    private function tariffVersions(): array
    {
        config(['tariffler.connection' => DB::getDefaultConnection()]);
        if (DB::scalar("SELECT to_regclass('commerce.trf_plan_versions')") === null) {
            $schema = (new CoreSchemaSets)->sets()[0];
            foreach (glob($schema->path.'/*.php') as $file) {
                (require $file)->up();
            }
        }

        $space = (string) Str::uuid7();
        $plan = (string) Str::uuid7();
        config(['tariffler.space_id' => $space]);
        $publisher = ['namespace' => 'edufy', 'type' => 'service', 'external_id' => 'commerce'];
        DB::table('trf_spaces')->insert([
            'id' => $space, 'seller_namespace' => 'edufy', 'seller_type' => 'platform',
            'seller_external_id' => 'edufy', 'environment' => 'test', 'namespace' => 'edufy', 'space_key' => $space,
        ]);
        DB::table('trf_plans')->insert([
            'space_id' => $space, 'id' => $plan, 'plan_key' => 'b2c_parent', 'family_key' => 'b2c_parent', 'title' => 'Parent',
        ]);
        $catalog = app(CatalogStore::class);
        $published = $catalog->createDraft($space, $plan, 1);
        $draft = $catalog->createDraft($space, $plan, 2);
        DB::table('trf_plan_versions')->where(['space_id' => $space, 'id' => $published])->update([
            'state' => 'published', 'terms_digest' => hash('sha256', '[]'),
            'published_at' => now(), 'published_by' => json_encode($publisher, JSON_THROW_ON_ERROR),
        ]);

        return [$published, $draft];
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
