<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Contingent\Application\Ports\School\SchoolMembershipReader as ContingentMembershipPort;
use Contingent\Application\Ports\School\SchoolPermissionReader as ContingentPermissionPort;
use Contingent\ContingentServiceProvider;
use Contingent\Contracts\SchoolMembershipData as OwnerMembershipData;
use Contingent\Contracts\SchoolMembershipReader as MembershipOwner;
use Contingent\Infrastructure\Authorization\LocalSchoolPermissionReader;
use Contingent\Infrastructure\SchoolMembershipEloquentReader;
use Contingent\Infrastructure\SchoolOrg\SchoolMembershipAdapter;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SchoolOrg\Application\Ports\School\SchoolMembershipReader;
use SchoolOrg\Contracts\SchoolMembershipData;
use SchoolOrg\Contracts\SchoolMembershipReader as MembershipContract;
use SchoolOrg\Contracts\SchoolPermissionReader as PermissionOwner;
use SchoolOrg\Infrastructure\Authorization\LocalSchoolMembershipReader;

uses(ServiceTestCase::class);

const CORE_PORT_SCHOOL = '01920000-0000-7000-8000-0000000009d1';
const CORE_PORT_OTHER_SCHOOL = '01920000-0000-7000-8000-0000000009d2';

beforeEach(function (): void {
    // The unit suite loads SchoolOrg alone. These cross-module binding tests also exercise its supplier.
    app()->register(ContingentServiceProvider::class);
    Http::fake();
    Http::preventStrayRequests();
    $this->sql = [];
    DB::connection()->beforeExecuting(function (string $query): never {
        $this->sql[] = $query;
        throw new RuntimeException('Local school ports must delegate to their public owner contracts.');
    });
});

afterEach(function (): void {
    Http::assertNothingSent();
    expect($this->sql)->toBe([]);
});

it('resolves the SchoolOrg membership binding and preserves owner facts, ordering and explicit tenant', function (): void {
    $tenant = app(TenantContext::class);
    $key = new TenantKey('school', CORE_PORT_SCHOOL);
    $owner = Mockery::mock(MembershipContract::class);
    $owner->shouldReceive('schoolIds')->once()->with('actor')->andReturn([CORE_PORT_OTHER_SCHOOL, CORE_PORT_SCHOOL]);
    $owner->shouldReceive('inSchool')->once()->with('actor', CORE_PORT_SCHOOL)
        ->andReturnUsing(function () use ($tenant, $key): SchoolMembershipData {
            expect($tenant->key())->toEqual($key);

            return new SchoolMembershipData(true, true, ['director', 'teacher'], ['class-b', 'class-a']);
        });
    $owner->shouldReceive('inSchool')->once()->with('outsider', CORE_PORT_SCHOOL)
        ->andReturn(new SchoolMembershipData(false, false, [], []));
    $owner->shouldReceive('activeStaffUserIds')->once()->withNoArgs()->andReturn(['staff-b', 'staff-a']);
    $owner->shouldReceive('adminDirectorStaffUserIds')->once()->withNoArgs()->andReturn(['director']);
    app()->instance(MembershipContract::class, $owner);
    $reader = app(SchoolMembershipReader::class);

    expect($reader)->toBeInstanceOf(LocalSchoolMembershipReader::class)
        ->and($reader->schoolIds('actor'))->toBe([CORE_PORT_OTHER_SCHOOL, CORE_PORT_SCHOOL]);
    $tenant->runFor($key, function () use ($reader, $tenant, $key): void {
        $facts = $reader->inSchool('actor', CORE_PORT_SCHOOL);
        expect([$facts->student, $facts->parent, $facts->positions, $facts->homeroomClassIds, $facts->hasMembership()])
            ->toBe([true, true, ['director', 'teacher'], ['class-b', 'class-a'], true])
            ->and($reader->inSchool('outsider', CORE_PORT_SCHOOL)->hasMembership())->toBeFalse()
            ->and($reader->activeStaffUserIds())->toBe(['staff-b', 'staff-a'])
            ->and($reader->adminDirectorStaffUserIds())->toBe(['director'])
            ->and($tenant->key())->toEqual($key);
    });
});

it('adapts all membership facts from the owner including the source timestamp', function (): void {
    $updated = CarbonImmutable::parse('2026-11-05T17:00:02Z');
    $owner = Mockery::mock(MembershipOwner::class);
    $owner->shouldReceive('inSchool')->once()->with('actor', CORE_PORT_SCHOOL)
        ->andReturn(new OwnerMembershipData(false, true, ['teacher'], ['class-b'], $updated));
    app()->instance(MembershipOwner::class, $owner);

    $reader = app(MembershipContract::class);
    expect($reader)->toBeInstanceOf(SchoolMembershipAdapter::class)
        ->and($reader->inSchool('actor', CORE_PORT_SCHOOL))->toEqual(new SchoolMembershipData(false, true, ['teacher'], ['class-b'], $updated));
});

it('keeps the Contingent School membership alias on the actual owner reader', function (): void {
    expect(app(ContingentMembershipPort::class))->toBeInstanceOf(SchoolMembershipEloquentReader::class)
        ->and(is_a(ContingentMembershipPort::class, MembershipOwner::class, true))->toBeTrue();
});

it('resolves Contingent permissions through the public SchoolOrg contract and preserves denials', function (): void {
    $owner = Mockery::mock(PermissionOwner::class);
    $owner->shouldReceive('roleFor')->once()->with('actor', 'app.contingent.vetting.review')->andReturn('director');
    $owner->shouldReceive('roleFor')->once()->with('outsider', 'app.contingent.vetting.review')->andReturnNull();
    $owner->shouldReceive('actorIdsFor')->once()->with('app.contingent.vetting.review')->andReturn(['b', 'a']);
    app()->instance(PermissionOwner::class, $owner);
    $reader = app(ContingentPermissionPort::class);

    expect($reader)->toBeInstanceOf(LocalSchoolPermissionReader::class)
        ->and($reader->roleFor('actor', 'app.contingent.vetting.review'))->toBe('director')
        ->and($reader->roleFor('outsider', 'app.contingent.vetting.review'))->toBeNull()
        ->and($reader->actorIdsFor('app.contingent.vetting.review'))->toBe(['b', 'a']);
});

it('preserves real owner membership tenant guards before any IO', function (?string $school): void {
    $reader = app(SchoolMembershipReader::class);
    $key = $school === null ? TenantKey::platform() : new TenantKey('school', $school);

    expect(fn () => app(TenantContext::class)->runFor($key, fn () => $reader->inSchool('actor', CORE_PORT_SCHOOL)))
        ->toThrow(LogicException::class);
})->with([CORE_PORT_OTHER_SCHOOL, null]);

it('keeps real owner permission refusal for platform scope and malformed permissions', function (): void {
    $reader = app(ContingentPermissionPort::class);
    $tenant = app(TenantContext::class);
    $tenant->runFor(TenantKey::platform(), function () use ($reader): void {
        expect($reader->roleFor('actor', 'app.contingent.vetting.review'))->toBeNull()
            ->and($reader->actorIdsFor('app.contingent.vetting.review'))->toBe([]);
    });
    $tenant->runFor(new TenantKey('school', CORE_PORT_SCHOOL), function () use ($reader): void {
        expect($reader->roleFor('actor', 'contingent.vetting.review'))->toBeNull()
            ->and($reader->actorIdsFor('contingent.vetting.review'))->toBe([]);
    });
});

it('propagates owner failures through the real core port bindings without fallback IO', function (string $port, string $ownerContract, string $method, array $arguments, string $kind): void {
    $error = $kind === 'unavailable'
        ? new CapabilityUnavailable('school.owner', 'school', 'owner-refusal')
        : new DomainException('owner refused');
    $owner = Mockery::mock($ownerContract);
    $owner->shouldReceive($method)->once()->withArgs($arguments)->andThrow($error);
    app()->instance($ownerContract, $owner);
    $caught = null;
    try {
        app($port)->$method(...$arguments);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBe($error);
})->with([
    'school ids' => [SchoolMembershipReader::class, MembershipOwner::class, 'schoolIds', ['actor']],
    'school facts' => [SchoolMembershipReader::class, MembershipOwner::class, 'inSchool', ['actor', CORE_PORT_SCHOOL]],
    'active staff' => [SchoolMembershipReader::class, MembershipOwner::class, 'activeStaffUserIds', []],
    'admin staff' => [SchoolMembershipReader::class, MembershipOwner::class, 'adminDirectorStaffUserIds', []],
    'permission role' => [ContingentPermissionPort::class, PermissionOwner::class, 'roleFor', ['actor', 'app.contingent.vetting.review']],
    'permission recipients' => [ContingentPermissionPort::class, PermissionOwner::class, 'actorIdsFor', ['app.contingent.vetting.review']],
])->with(['unavailable', 'rejected']);
