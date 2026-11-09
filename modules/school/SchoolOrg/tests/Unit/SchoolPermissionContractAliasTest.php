<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use SchoolOrg\Application\Ports\School\SchoolPermissionReader as GuardedReader;
use SchoolOrg\Contracts\SchoolPermissionReader as PublicReader;
use SchoolOrg\Infrastructure\Authorization\MembershipPermissionReader;

uses(ServiceTestCase::class);

it('keeps the local School port a compatible extension of the public owner contract', function (): void {
    expect(is_subclass_of(GuardedReader::class, PublicReader::class))->toBeTrue()
        ->and((new ReflectionMethod(PublicReader::class, 'roleFor'))->getNumberOfRequiredParameters())->toBe(2)
        ->and((string) (new ReflectionMethod(PublicReader::class, 'roleFor'))->getReturnType())->toBe('?string')
        ->and((new ReflectionMethod(PublicReader::class, 'actorIdsFor'))->getNumberOfRequiredParameters())->toBe(1)
        ->and((string) (new ReflectionMethod(PublicReader::class, 'actorIdsFor'))->getReturnType())->toBe('array');
});

it('resolves the public contract to the same guarded instance as the existing port', function (): void {
    $public = app(PublicReader::class);

    expect($public)->toBeInstanceOf(MembershipPermissionReader::class)
        ->and($public)->toBeInstanceOf(GuardedReader::class)
        ->and($public)->toBe(app(GuardedReader::class));
});

it('goes through the existing abstract resolution, not a direct concrete binding', function (): void {
    $fake = new class implements GuardedReader
    {
        public array $calls = [];

        public function roleFor(string $actorId, string $permission): ?string
        {
            $this->calls[] = ['roleFor', $actorId, $permission];

            return $actorId === 'granted' ? 'director' : null;
        }

        public function actorIdsFor(string $permission): array
        {
            $this->calls[] = ['actorIdsFor', $permission];

            return ['a-1', 'a-2'];
        }
    };
    app()->scoped(GuardedReader::class, fn () => $fake);

    $public = app(PublicReader::class);

    expect($public)->toBe($fake)
        ->and($public->roleFor('granted', 'app.x.y'))->toBe('director')
        ->and($public->roleFor('denied', 'app.x.y'))->toBeNull()
        ->and($public->actorIdsFor('app.x.y'))->toBe(['a-1', 'a-2'])
        ->and($fake->calls)->toBe([['roleFor', 'granted', 'app.x.y'], ['roleFor', 'denied', 'app.x.y'], ['actorIdsFor', 'app.x.y']]);
});

it('keeps default refusal for missing school context and non-semantic permissions unchanged', function (): void {
    $public = app(PublicReader::class);
    $legacy = app(GuardedReader::class);
    $actor = '00000000-0000-7000-8000-000000000001';

    expect($public->roleFor($actor, 'app.contingent.vetting.review'))->toBeNull()
        ->and($public->actorIdsFor('app.contingent.vetting.review'))->toBe([])
        ->and($public->roleFor($actor, 'app.contingent.vetting.review'))->toBe($legacy->roleFor($actor, 'app.contingent.vetting.review'));

    app(TenantContext::class)->runFor(new TenantKey('school', '00000000-0000-7000-8000-0000000000aa'), function () use ($public, $actor): void {
        expect($public->roleFor($actor, 'contingent.vetting.review'))->toBeNull()
            ->and($public->actorIdsFor('contingent.vetting.review'))->toBe([]);
    });
});
