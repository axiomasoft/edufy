<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature;

use Billing\Contracts\SchoolPortalEntitlementPort;
use Billing\Database\Seeders\TarifflerCatalogSeeder;
use Billing\Tests\Unit\Cutover\SchoolPortalAuthorityFixture;
use Closure;
use Commerz\Catalog\Products\Contracts\Products;
use Commerz\Catalog\Products\Data\CreateProduct;
use Commerz\Catalog\Products\Data\UpdateProduct;
use Commerz\Catalog\ProductTypes\Contracts\ProductTypes;
use Commerz\Catalog\ProductTypes\Data\CreateProductType;
use Commerz\Configuration\CommerzOptions;
use Commerz\Configuration\StockMode;
use Commerz\Context\CommerceContext;
use Commerz\Context\Contracts\ContextResolver;
use Commerz\Identity\CustomerRef;
use Commerz\Identity\SellableRef;
use Commerz\Measures\LocalizedText;
use Commerz\Money\Currency;
use Commerz\Money\Money;
use Commerz\Panels\Contracts\PanelPermissions;
use Commerz\Ports\Customers\Contracts\CustomerDirectory;
use Commerz\Ports\Customers\Data\CustomerProfile;
use Commerz\Ports\Delivery\Data\Address;
use Commerz\Ports\Privacy\Contracts\PiiCipherPort;
use Commerz\Ports\Sellables\Contracts\Sellables;
use Commerz\Ports\Sellables\Data\SellableSnapshot;
use Commerz\Ports\Sellables\Enums\SellableKind;
use Commerz\Pricing\PriceLists\Contracts\PriceLists;
use Commerz\Pricing\PriceLists\Data\CreatePriceList;
use Commerz\Pricing\PriceLists\Data\UpdatePriceList;
use Commerz\Promotions\Coupons\Contracts\Coupons;
use Commerz\Promotions\Coupons\Data\CreateCoupon;
use Commerz\Promotions\Coupons\Data\DisableCoupon;
use Commerz\Promotions\Definitions\Contracts\PromotionDefinitions;
use Commerz\Promotions\Definitions\Data\CreatePromotion;
use Commerz\Promotions\Rules\Data\RuleSpec;
use Commerz\Promotions\Rules\Enums\PromotionStage;
use Commerz\Sales\Carts\Contracts\Carts;
use Commerz\Sales\Carts\Data\AddCartLine;
use Commerz\Sales\Carts\Data\CreateCart;
use Commerz\Sales\Carts\Data\SetCartAddress;
use Commerz\Sales\Carts\Enums\AddressRole;
use Commerz\Sales\Checkout\Contracts\Checkout;
use Commerz\Sales\Checkout\Data\PlaceOrder;
use Commerz\Sales\Configuration\SalesOptions;
use Commerz\Sales\Orders\Contracts\Orders;
use Commerz\Sales\Orders\Data\CancelOrder;
use Commerz\Sales\Orders\Data\OrderView;
use Commerz\Sales\Orders\Enums\CancelReason;
use Commerz\Schema\CommerzSchemaSets;
use Commerz\Stores\Data\ChannelId;
use DateTimeImmutable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Marketplace\Database\Seeders\CommerzBaseStoresSeeder;
use Marketplace\Domain\Models\AiCreditPack;
use Marketplace\Domain\Models\SchoolPortal;
use Marketplace\Infrastructure\Commerz\EdufyPanelPermissions;
use Marketplace\Infrastructure\Commerz\EdufyPiiCipherAdapter;
use Marketplace\Infrastructure\Commerz\SchoolPortalProvisioner;
use Packman\Schema\Enums\SchemaScope;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

final class CommerzWiringAndSchoolIsolationTest extends ServiceTestCase
{
    private const string SCHOOL_A = '01920000-0000-7000-8000-0000000000a1';

    private const string SCHOOL_B = '01920000-0000-7000-8000-0000000000b1';

    private const string SCHOOL_WITHOUT_ENTITLEMENT = '01920000-0000-7000-8000-0000000000c1';

    public function test_s21_real_boot_keeps_commerz_migrations_in_marketplace(): void
    {
        $core = CommerzOptions::fromArray(config('commerz'));
        self::assertSame(StockMode::Inventory, $core->stock);
        self::assertSame(SchemaScope::Central, $core->schemaScope);
        self::assertSame('cmz_', config('commerz.table_prefix'));
        $sales = SalesOptions::fromArray(config('commerz-sales'));
        self::assertFalse($sales->requireDelivery);
        self::assertTrue($sales->multiOrderSplit);
        self::assertSame('sequence', $sales->numberGenerator);

        self::assertFalse(config('packman.schema.auto_load_migrations'));
        $paths = CommerzSchemaSets::migrationPaths($this->app);
        self::assertCount(10, $paths);
        foreach ($this->app->make('migrator')->paths() as $path) {
            self::assertNotContains(realpath($path), array_map(realpath(...), $paths));
        }
        self::assertInstanceOf(EdufyPanelPermissions::class, app(PanelPermissions::class));
        self::assertInstanceOf(SchoolPortalEntitlementPort::class, app(SchoolPortalEntitlementPort::class));
        self::assertInstanceOf(SchoolPortalProvisioner::class, app(SchoolPortalProvisioner::class));
        $scheduled = array_map(static fn ($event): string => $event->command ?? '', app(Schedule::class)->events());
        foreach (['commerz:outbox:relay', 'commerz:sales:expire-orders', 'commerz:subscriptions:bill'] as $command) {
            self::assertStringContainsString($command, implode("\n", $scheduled));
        }
    }

    public function test_seeded_base_channels_and_credit_pack_survive_repeated_seeding(): void
    {
        $this->withCommerzSchema(function (): void {
            $this->app->call([new CommerzBaseStoresSeeder, 'run']);
            $pack = AiCreditPack::query()->where('sku', CommerzBaseStoresSeeder::SCHOOL_AI_PACK)->firstOrFail();
            $this->app->call([new CommerzBaseStoresSeeder, 'run']);
            self::assertSame($pack->id, AiCreditPack::query()->where('sku', $pack->sku)->sole()->id);
            self::assertNotSame('', trim($pack->title));

            $rows = DB::table('cmz_stores')->join('cmz_channels', 'cmz_stores.id', '=', 'cmz_channels.store_id')
                ->join('cmz_markets', 'cmz_markets.channel_id', '=', 'cmz_channels.id')
                ->join('cmz_market_countries', 'cmz_market_countries.market_id', '=', 'cmz_markets.id')
                ->whereIn('cmz_stores.code', ['edufy_main', 'edufy_b2b'])
                ->where('cmz_market_countries.country', 'RU')
                ->where('cmz_stores.default_currency', 'RUB')
                ->select('cmz_stores.code as store', 'cmz_channels.code as channel', 'cmz_channels.id')
                ->get()->keyBy('store');
            self::assertSame('b2c_web', $rows['edufy_main']->channel);
            self::assertSame('b2b_procurement', $rows['edufy_b2b']->channel);
            $resolver = app(ContextResolver::class);
            self::assertSame($rows['edufy_main']->id, $resolver->resolve()->channel->value);
            self::assertSame($rows['edufy_b2b']->id, $resolver->resolve(new ChannelId($rows['edufy_b2b']->id))->channel->value);
        });
    }

    public function test_s15_rejects_foreign_channel_and_direct_reads_and_writes_by_uuid(): void
    {
        $this->installCommerzSchema();
        $password = getenv('EDUFY_TEST_OWNER_PASSWORD');
        self::assertIsString($password);
        config(['database.connections.commerce.password' => $password]);
        DB::setDefaultConnection('commerce');
        self::assertSame('commerce_runtime', DB::scalar('SELECT session_user'));
        $this->app->call([new TarifflerCatalogSeeder, 'run']);
        SchoolPortalAuthorityFixture::bind(self::SCHOOL_A, self::SCHOOL_B, self::SCHOOL_WITHOUT_ENTITLEMENT);
        $this->grantSchoolPortal(self::SCHOOL_A);
        $this->grantSchoolPortal(self::SCHOOL_B);
        $a = $this->school(self::SCHOOL_A, function (): SchoolPortal {
            $provisioner = app(SchoolPortalProvisioner::class);
            $portal = $provisioner->provision(self::SCHOOL_A, 'school-a', 'School A');
            self::assertSame($portal->channel_id, $provisioner->provision(self::SCHOOL_A, 'school-a', 'School A')->channel_id);
            self::assertSame($portal->channel_id, app(ContextResolver::class)->resolve()->channel->value);

            return $portal;
        });
        $b = $this->school(self::SCHOOL_B, fn () => app(SchoolPortalProvisioner::class)->provision(self::SCHOOL_B, 'school-b', 'School B'));
        self::assertNotSame($a->store_id, $b->store_id);
        self::assertNotSame($a->channel_id, $b->channel_id);
        $this->assertPublicCatalogChannels([
            self::SCHOOL_A => $a->channel_id, self::SCHOOL_B => $b->channel_id, self::SCHOOL_WITHOUT_ENTITLEMENT => null,
        ]);
        $this->school(self::SCHOOL_WITHOUT_ENTITLEMENT, fn () => $this->assertForbidden(
            fn () => app(SchoolPortalProvisioner::class)->provision(self::SCHOOL_WITHOUT_ENTITLEMENT, 'denied', 'No entitlement'),
            'school_portal_entitlement_required',
        ));

        $channelA = new ChannelId($a->channel_id);
        $channelB = new ChannelId($b->channel_id);
        $portals = app(SchoolPortalProvisioner::class);
        $products = app(Products::class);
        $priceLists = app(PriceLists::class);
        $coupons = app(Coupons::class);
        $orders = app(Orders::class);

        [$product, $priceList, $coupon, $order] = $this->school(self::SCHOOL_A, function () use ($portals, $channelA, $products, $priceLists, $coupons): array {
            $name = LocalizedText::of('ru', 'School A');
            $type = app(ProductTypes::class)->create(new CreateProductType('school-merch', $name));
            $product = $portals->create('product', $channelA, fn () => $products->create(new CreateProduct($type->id, 'school-a-book', $name)));
            $priceList = $portals->create('price_list', $channelA, fn (ChannelId $channel) => $priceLists->create(
                new CreatePriceList('school-a-prices', 'School A', Currency::of('RUB'), [$channel]),
            ));
            $promotion = $portals->create('promotion', $channelA, fn (ChannelId $channel) => app(PromotionDefinitions::class)->create(
                new CreatePromotion('school-a-discount', 'School A', PromotionStage::Cart, 'coupon', [$channel],
                    [new RuleSpec('order.percent_off', ['rateBp' => 1000])]),
            ));
            $coupon = $portals->create('coupon', $channelA, fn () => $coupons->create(new CreateCoupon($promotion->id, 'SCHOOL-A')));
            $context = app(ContextResolver::class)->resolve($channelA);
            $order = $portals->create('order', $channelA, fn () => $this->placeOrder($context));

            return [$product, $priceList, $coupon, $order];
        });

        $operations = [
            ['product', $product->id, fn () => $products->find($product->id),
                fn () => $products->update(new UpdateProduct($product->id, name: LocalizedText::of('ru', 'School B')))],
            ['price_list', $priceList->id, fn () => $priceLists->find($priceList->id),
                fn () => $priceLists->update(new UpdatePriceList($priceList->id, name: 'School B'))],
            ['coupon', $coupon->id, fn () => $coupons->find($coupon->id), fn () => $coupons->disable(new DisableCoupon($coupon->id))],
            ['order', $order->id, fn () => $orders->find($order->id),
                fn () => $orders->cancel(new CancelOrder($order->id, CancelReason::Operator))],
        ];

        $this->school(self::SCHOOL_B, function () use ($portals, $channelA, $channelB, $operations): void {
            self::assertSame($channelB->value, app(ContextResolver::class)->resolve()->channel->value);
            $this->assertForbidden(fn () => $portals->provision(self::SCHOOL_A, 'school-a', 'School A'));
            $this->assertForbidden(fn () => app(ContextResolver::class)->resolve($channelA));
            $this->assertForbidden(fn () => app(ContextResolver::class)->resolve(ChannelId::generate()));
            foreach ($operations as [$type, $id, $read, $write]) {
                $this->assertForbidden(fn () => $portals->read($type, $id->value, $channelB, $read));
                $this->assertForbidden(fn () => $portals->write($type, $id->value, $channelB, $write));
                $this->assertForbidden(fn () => $portals->read($type, $id->value, $channelA, $read));
                $this->assertForbidden(fn () => $portals->write($type, $id->value, $channelA, $write));
            }
        });

        $this->school(self::SCHOOL_A, function () use ($portals, $channelA, $operations, $products, $product, $orders, $order): void {
            foreach ($operations as [$type, $id, $read]) {
                self::assertEquals($id, $portals->read($type, $id->value, $channelA, $read)->id);
            }
            $name = LocalizedText::of('ru', 'School A updated');
            $portals->write('product', $product->id->value, $channelA,
                fn () => $products->update(new UpdateProduct($product->id, name: $name)));
            $updated = $portals->read('product', $product->id->value, $channelA, fn () => $products->find($product->id));
            self::assertEquals($name, $updated->name);
            self::assertSame('buyer@example.test', $order->customerEmail);
            self::assertSame(1, $orders->erasePersonalData($order->customer));
            $erased = $orders->find($order->id);
            self::assertNull($erased->customerName);
            self::assertNull($erased->customerEmail);
            self::assertSame([], $erased->billingAddress?->lines);
            self::assertSame('RU', $erased->billingAddress?->country);
            self::assertEquals($order->total, $erased->total);
        });
    }

    private function assertPublicCatalogChannels(array $channels): void
    {
        $token = str_repeat('public-commerce-test', 2);
        config(['commerce.wire.credentials' => [[
            'caller' => 'public', 'sha256' => hash('sha256', $token), 'testing' => true,
            'operations' => ['commerce.storefront.catalog'],
        ]]]);
        $this->app->forgetInstance(WireKernel::class);
        foreach ($channels as $school => $channel) {
            $context = new CallContext(CallContext::uuid(), CallContext::uuid(), [
                'owner' => 'commerce', 'type' => 'school', 'id' => $school, 'purpose' => 'storefront.catalog',
            ]);
            $reply = app(WireKernel::class)->handle('POST', '/internal/v1/storefront/catalog', ['authorization' => 'Bearer '.$token],
                json_encode($context->envelope([], false), JSON_THROW_ON_ERROR));
            self::assertSame($channel === null ? 403 : 200, $reply->status, $reply->json());
            if ($channel !== null) {
                self::assertSame($channel, json_decode($reply->json(), true, flags: JSON_THROW_ON_ERROR)['data']['result']['channel_id']);
            }
        }
    }

    public function test_pii_key_purpose_separation_and_authenticated_encryption(): void
    {
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $cipher = app(PiiCipherPort::class);
        self::assertInstanceOf(EdufyPiiCipherAdapter::class, $cipher);
        $email = 'buyer@example.test';
        $envelope = $cipher->encrypt($email, 'order.email');
        self::assertTrue($cipher->isEncrypted($envelope));
        self::assertNotSame($envelope, $cipher->encrypt($email, 'order.email'));
        self::assertSame($email, $cipher->decrypt($envelope, 'order.email'));
        $digest = $cipher->blindIndex($email, 'order.email');
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $digest);
        self::assertSame($digest, $cipher->blindIndex($email, 'order.email'));
        self::assertNotSame($digest, $cipher->blindIndex($email, 'customer.email'));
        $this->expectException(InvalidArgumentException::class);
        $cipher->decrypt($envelope, 'customer.email');
    }

    public function test_postgres_catalog_matches_commerz_ownership_and_rollback_rejects_suite_database(): void
    {
        $this->withCommerzSchema(function (): void {
            $objects = array_filter(ServiceCatalog::read('data-ownership.json')['objects'], static fn (array $object): bool => $object['owner_module'] === 'Marketplace'
                && str_ends_with($object['creator']['path'] ?? '', '2026_12_05_000100_install_commerz_schema_and_school_portals.php'));
            self::assertCount(140, $objects);
            $actual = DB::select(<<<'SQL'
                SELECT CASE c.relkind WHEN 'S' THEN 'sequence:' ELSE 'table:' END || c.relname AS id
                FROM pg_catalog.pg_class c
                WHERE c.relnamespace = 'commerce'::regnamespace AND c.relkind IN ('r', 'p', 'S')
                  AND (starts_with(c.relname, 'cmz_') OR c.relname IN ('mkt_school_portals','mkt_ai_credit_packs','mkt_tutor_packs'))
                UNION ALL
                SELECT 'function:' || proname FROM pg_catalog.pg_proc
                WHERE pronamespace = 'commerce'::regnamespace AND starts_with(proname, 'cmz_')
                UNION ALL
                SELECT 'trigger:' || c.relname || '.' || t.tgname
                FROM pg_catalog.pg_trigger t JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
                WHERE c.relnamespace = 'commerce'::regnamespace AND starts_with(c.relname, 'cmz_') AND NOT t.tgisinternal
                SQL);
            self::assertEqualsCanonicalizing(array_column($objects, 'id'), array_column($actual, 'id'));

            $constraints = DB::select(<<<'SQL'
                SELECT pg_get_constraintdef(oid) AS ddl FROM pg_catalog.pg_constraint
                WHERE conrelid IN ('commerce.cmz_cart_placements'::regclass, 'commerce.cmz_orders'::regclass, 'commerce.cmz_order_groups'::regclass)
                SQL);
            $ddl = implode("\n", array_column($constraints, 'ddl'));
            self::assertStringContainsString('UNIQUE (cart_id, mode)', $ddl);
            self::assertSame(2, substr_count($ddl, 'FOREIGN KEY (cart_id, placement_mode) REFERENCES cmz_cart_placements(cart_id, mode)'));
            self::assertMatchesRegularExpression('/FOREIGN KEY \(order_id, cart_id\) REFERENCES (?:commerce\.)?cmz_orders\(id, cart_id\)(?: ON DELETE NO ACTION)? DEFERRABLE INITIALLY DEFERRED/', $ddl);
            self::assertMatchesRegularExpression('/FOREIGN KEY \(order_group_id, cart_id\) REFERENCES (?:commerce\.)?cmz_order_groups\(id, cart_id\)(?: ON DELETE NO ACTION)? DEFERRABLE INITIALLY DEFERRED/', $ddl);

            $flag = getenv('EDUFY_DB_DISPOSABLE');
            putenv('EDUFY_DB_DISPOSABLE=1');
            try {
                $this->expectException(LogicException::class);
                $this->expectExceptionMessage('current run-owned disposable clean-install database');
                $this->migration()->down();
            } finally {
                putenv($flag === false ? 'EDUFY_DB_DISPOSABLE' : 'EDUFY_DB_DISPOSABLE='.$flag);
            }
        });
    }

    private function withCommerzSchema(Closure $test): void
    {
        $this->installCommerzSchema();
        DB::beginTransaction();
        try {
            $test();
        } finally {
            DB::rollBack();
        }
    }

    private function installCommerzSchema(): void
    {
        self::assertGreaterThanOrEqual(190000, (int) DB::scalar('SHOW server_version_num'));
        if (DB::scalar("SELECT to_regclass('commerce.mkt_school_portals')") === null) {
            $this->migration()->up();
        }
    }

    private function grantSchoolPortal(string $schoolId): void
    {
        $space = config('tariffler.space_id');
        $version = DB::connection('commerce')->table('trf_plan_versions as v')
            ->join('trf_plans as p', fn ($join) => $join->on('p.space_id', '=', 'v.space_id')->on('p.id', '=', 'v.plan_id'))
            ->where(['v.space_id' => $space, 'p.plan_key' => 'b2b_private_school', 'v.version' => 1])
            ->sole(['v.id'])->id;
        $school = new Ref('edufy', 'school', $schoolId);
        $actor = new Ref('edufy', 'service', 'commerce');
        $evidence = new Ref('edufy', 'test', 'school_portal');
        $from = new DateTimeImmutable('-1 minute');
        $assignment = (string) Str::uuid7();
        $key = (string) Str::uuid7();
        $input = AssignPlan::input($version, $school, $from, null, $evidence, 'school_lesson');
        $proof = new AdminProof($actor, $actor, $space, AssignPlan::ACTION, $assignment, $key,
            AdminProof::digest($actor, $actor, $space, AssignPlan::ACTION, $assignment, $key, 0, $input), new DateTimeImmutable('+1 minute'));

        self::assertNull(app(AssignPlan::class)->assign($space, $assignment, $version, $school, $from, null, 0,
            $key, $proof, $evidence, 'school_lesson')->rejection);
    }

    private function migration(): object
    {
        return require dirname(__DIR__, 2).'/database/migrations/2026_12_05_000100_install_commerz_schema_and_school_portals.php';
    }

    private function school(string $id, Closure $test): mixed
    {
        return app(TenantRuntime::class)->run(
            Selection::tenant(new IsolationIdentity('school', $id), new ProfileRef('laravel-scoped', 1)),
            new Purpose('marketplace:school-portal'),
            $test,
        );
    }

    private function assertForbidden(Closure $operation, string $reason = 'cross_school_commerce_forbidden'): void
    {
        try {
            $operation();
            self::fail('A forbidden commerce operation completed.');
        } catch (HttpExceptionInterface $error) {
            self::assertSame(403, $error->getStatusCode());
            self::assertSame($reason, $error->getMessage());
        }
    }

    private function placeOrder(CommerceContext $context): OrderView
    {
        $ref = SellableRef::of('test.digital', 'a');
        $snapshot = new SellableSnapshot($ref, 'DIGITAL', 'Digital', SellableKind::Digital, false, basePrice: Money::of('100.00', 'RUB'));
        $sellables = $this->createStub(Sellables::class);
        $sellables->method('resolve')->willReturn($snapshot);
        $sellables->method('resolveMany')->willReturn([(string) $ref => $snapshot]);
        $this->app->instance(Sellables::class, $sellables);
        $customer = CustomerRef::of('edufy', 'test-buyer');
        $customers = $this->createStub(CustomerDirectory::class);
        $customers->method('find')->willReturn(new CustomerProfile($customer, [], 'buyer@example.test', 'Buyer'));
        $this->app->instance(CustomerDirectory::class, $customers);

        $carts = app(Carts::class);
        $cart = $carts->create(new CreateCart($context->withCustomer($customer)));
        $carts->addLine(new AddCartLine($cart->id, $ref, 1));
        $carts->setAddress(new SetCartAddress($cart->id, AddressRole::Billing, new Address('RU', lines: ['Test address'])));

        return app(Checkout::class)->place(new PlaceOrder($cart->id, $carts->quote($cart->id)->total));
    }
}
