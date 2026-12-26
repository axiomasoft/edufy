<?php

declare(strict_types=1);

namespace Billing\Tests\Unit;

use Billing\Contracts\Segments\ActorSegment;
use Billing\Contracts\Segments\CanonicalRef;
use Billing\Contracts\Segments\ResolvedActorSegment;
use Billing\Contracts\Segments\ServiceContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tenant\Data\Context\ProfileRef;
use Tenant\Enums\IsolationMode;

final class CanonicalRefMappingTest extends TestCase
{
    private const ID = '01920000-0000-7000-8000-000000000001';

    private const PARENT = '01920000-0000-7000-8000-000000000002';

    private const INSTALL = '00000000-0000-7000-8000-000000000001';

    private Container $previous;

    protected function setUp(): void
    {
        $this->previous = Container::getInstance();
        $container = new Container;
        Container::setInstance($container);
        $container->instance('config', new Repository);
        config(['files.vaulter.edufy_platform_tenant_uuid' => self::INSTALL]);
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previous);
    }

    public static function projections(): iterable
    {
        yield 'ministry' => [ActorSegment::Ministry, 'ministry', 'ministry', 'ministry', 'b2b_unit:ministry', null, null];
        yield 'region' => [ActorSegment::Region, 'region', 'ministry', 'region', 'b2b_unit:region', null, self::PARENT];
        yield 'school network' => [ActorSegment::SchoolNetwork, 'school_network', 'ministry', 'school_network', 'b2b_unit:network', null, self::PARENT];
        yield 'public school' => [ActorSegment::PublicSchool, 'school', 'school', 'school', 'b2b_unit:school', 'seller:school', null];
        yield 'private school' => [ActorSegment::PrivateSchool, 'school', 'school', 'school', 'b2b_unit:school', 'seller:school', null];
        yield 'school tutor' => [ActorSegment::SchoolTutor, 'school_staff', 'school', null, 'customer:user', null, self::PARENT];
        yield 'private tutor' => [ActorSegment::PrivateTutor, 'tutor', 'person', 'tutor', 'customer:user', 'seller:tutor', null];
        yield 'parent' => [ActorSegment::Parent, 'parent', 'person', 'parent', 'customer:user', null, null];
        yield 'student at school' => [ActorSegment::Student, 'student', 'school', null, 'customer:user', null, self::PARENT];
        yield 'student at home' => [ActorSegment::Student, 'student', 'person', null, 'customer:user', null, null];
        yield 'platform' => [ActorSegment::PlatformSeller, 'platform', 'platform', 'platform_seller', null, 'seller:edufy_platform', null];
    }

    #[DataProvider('projections')]
    public function test_projections(ActorSegment $segment, string $type, string $scope, ?string $account,
        ?string $customer, ?string $seller, ?string $parent): void
    {
        $platform = $segment === ActorSegment::PlatformSeller;
        $id = $platform ? 'installation' : self::ID;
        $ref = new CanonicalRef($segment, $id);
        $key = $ref->toTenantKey($parent);
        self::assertSame($scope, $key->type);
        self::assertContains($key->type, TenantKey::TYPES);
        self::assertSame($platform ? null : ($parent ?? $id), $key->id);
        self::assertSame(['namespace' => 'edufy', 'type' => $type, 'external_id' => $id], $ref->toTarifflerRefArray());
        self::assertSame($scope.':'.($parent ?? $id), $ref->toDomainTenantRef($parent));
        self::assertSame($platform ? self::INSTALL : ($parent ?? $id), $ref->toVaulterHostUuid($parent));
        self::assertSame($account === null ? null : 'acct:'.$account.':'.($platform ? self::INSTALL : $id), $ref->toBilliumAccountRef());
        self::assertSame($customer === null ? null : $customer.':'.$id, $ref->toCommerzCustomerRef());
        $sellerRef = $platform || $seller === null ? $seller : $seller.':'.$id;
        self::assertSame($sellerRef, $ref->toBilliumSellerRef());
        self::assertSame($sellerRef, $ref->toCommerzSellerRef());
    }

    public function test_hierarchy_selections_keep_their_extension_under_ministry_and_platform(): void
    {
        foreach (['regionId' => ActorSegment::Region, 'networkId' => ActorSegment::SchoolNetwork] as $name => $segment) {
            $ref = new CanonicalRef($segment, self::ID);
            foreach ([null, self::PARENT] as $parent) {
                $context = $parent === null ? ServiceContext::PlatformAdmin : ServiceContext::PortalCommerce;
                $refs = [$name => self::ID, 'serviceContext' => $context->value];
                $resolved = new ResolvedActorSegment($ref, $ref->toBilliumAccountRef(), $ref->toTenantKey($parent), $refs, $context, []);
                $selection = $resolved->toSelection(new ProfileRef('laravel-scoped', 1));
                self::assertSame($parent === null ? IsolationMode::Single : IsolationMode::Tenant, $selection->mode);
                self::assertSame($parent === null ? 'platform' : 'ministry', $selection->identity->namespace);
                self::assertSame($parent ?? 'installation', $selection->identity->id);
                self::assertSame('edufy:hierarchy', $selection->extensions[0]->type);
                self::assertSame($refs, $selection->extensions[0]->refs);
            }
        }
    }

    public static function invalidPlatformKeys(): iterable
    {
        yield [null];
        yield ['platform:installation'];
        yield ['00000000-0000-7000-8000-00000000000A'];
    }

    #[DataProvider('invalidPlatformKeys')]
    public function test_refuses_invalid_platform_host_uuid(?string $uuid): void
    {
        config(['files.vaulter.edufy_platform_tenant_uuid' => $uuid]);
        $this->expectException(InvalidArgumentException::class);
        (new CanonicalRef(ActorSegment::PlatformSeller, 'installation'))->toVaulterHostUuid();
    }

    public function test_staff_requires_school_scope(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CanonicalRef(ActorSegment::SchoolTutor, self::ID))->toTenantKey();
    }
}
