<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\CapabilityUnavailable;
use Identity\Application\Authorization\ExplicitSchoolContextResolver;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Application\Ports\Authorization\AuthorizationEngine;
use Identity\Contracts\SchoolContextResolver;
use Identity\Contracts\SchoolMembershipData;
use Identity\Contracts\SchoolMembershipReader;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\AdminPermission;
use Illuminate\Support\Str;

it('fails closed when the container resolves school context without the capability', function (): void {
    expect(fn () => app(SchoolContextResolver::class)->availableSchools((string) Str::uuid7()))
        ->toThrow(CapabilityUnavailable::class);
});

it('requires an explicit school and refuses one the membership double does not list', function (): void {
    $schools = [(string) Str::uuid7(), (string) Str::uuid7()];
    $student = User::factory()->create();
    $reader = new class($schools) implements SchoolMembershipReader
    {
        public function __construct(private array $schools) {}

        public function schoolIds(string $userId): array
        {
            return $this->schools;
        }

        public function inSchool(string $userId, string $schoolId): SchoolMembershipData
        {
            return new SchoolMembershipData(false, false, [], []);
        }

        public function activeStaffUserIds(): array
        {
            return [];
        }

        public function adminDirectorStaffUserIds(): array
        {
            return [];
        }
    };
    $resolver = new ExplicitSchoolContextResolver(memberships: $reader, tenant: app(TenantContext::class), authorization: app(AuthorizationEngine::class));
    expect($resolver->availableSchools($student->id))->toEqualCanonicalizing($schools);
    expect(fn () => $resolver->resolve(userId: $student->id, explicitSchoolId: null))->toThrow(SchoolContextException::class);
    expect($resolver->resolve(userId: $student->id, explicitSchoolId: $schools[1]))->toBe($schools[1]);
    $outsider = User::factory()->create();
    $empty = new ExplicitSchoolContextResolver(
        memberships: new class implements SchoolMembershipReader
        {
            public function schoolIds(string $userId): array
            {
                return [];
            }

            public function inSchool(string $userId, string $schoolId): SchoolMembershipData
            {
                return new SchoolMembershipData(false, false, [], []);
            }

            public function activeStaffUserIds(): array
            {
                return [];
            }

            public function adminDirectorStaffUserIds(): array
            {
                return [];
            }
        },
        tenant: app(TenantContext::class),
        authorization: app(AuthorizationEngine::class),
    );
    expect(fn () => $empty->resolve(userId: $outsider->id, explicitSchoolId: $schools[0]))->toThrow(SchoolContextException::class);
});

it('gives a platform admin only the two identity admin permissions', function (): void {
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $plain = User::factory()->create();
    $engine = app(AuthorizationEngine::class);
    expect($engine->grants(user: $admin, panelId: 'admin', permission: 'admin.'.AdminPermission::AccountMerge->value))->toBeTrue()
        ->and($engine->grants(user: $admin, panelId: 'admin', permission: 'admin.'.AdminPermission::SchoolCreate->value))->toBeTrue()
        ->and($engine->grants(user: $plain, panelId: 'admin', permission: 'admin.'.AdminPermission::AccountMerge->value))->toBeFalse()
        ->and($engine->grants(user: $admin, panelId: 'app', permission: 'app.contingent.documents.read'))->toBeFalse()
        ->and($engine->grants(user: $admin, panelId: 'gov', permission: 'gov.schools.dashboard.view'))->toBeFalse()
        ->and($engine->lastException)->toBeNull();
});

it('does not treat a merged platform admin as still granted', function (): void {
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $admin->forceFill(['merged_into_id' => User::factory()->create()->id, 'merged_at' => now()])->save();
    expect(app(AuthorizationEngine::class)->grants(user: $admin, panelId: 'admin', permission: 'admin.'.AdminPermission::AccountMerge->value))->toBeFalse();
});
