<?php

declare(strict_types=1);

use AzGuard\Contracts\PermissionResolverInterface;
use Government\Application\Ministry\MinistryContextRunner;
use Government\Application\Ministry\MinistrySchoolDashboardReader;
use Government\Authorization\GovPermissionCatalog;
use Government\Authorization\MinistryContextualRoleGrantSource;
use Government\Authorization\MinistryOfficialRole;
use Government\Contracts\MinistryJurisdiction;
use Government\Contracts\MinistrySeeLevel;
use Government\Contracts\MinistryVisibilityTarget;
use Government\Domain\Ministry\Actions\ChangeSchoolJurisdiction;
use Government\Domain\Ministry\Actions\GrantMinistryMembership;
use Government\Domain\Ministry\Actions\RevokeMinistryMembership;
use Government\Domain\Models\GovMinistrySchoolStatsDaily;
use Government\Domain\Models\Ministry;
use Government\Domain\Models\MinistryStaff;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Platform\Contracts\TenantContext;
use Platform\Domain\Models\AuditLog;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->ministry = Ministry::factory()->create();
    $this->otherMinistry = Ministry::factory()->create();
    $this->official = User::factory()->create();
    $this->school = School::factory()->create();
    $this->tenant = app(TenantContext::class);
    $actor = User::factory()->create();

    $this->tenant->runForSchool(
        schoolId: $this->school->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $this->school->id,
            newMinistryId: $this->ministry->id,
            actorId: $actor->id,
            effectiveFrom: '2026-01-01',
        ),
    );

    $this->tenant->runPlatform(fn () => app(GrantMinistryMembership::class)->execute(
        userId: $this->official->id,
        ministryId: $this->ministry->id,
        position: 'Analyst',
        actorId: $actor->id,
    ));
});

it('official_sees_dashboard_for_school_in_jurisdiction', function (): void {
    $this->tenant->runForSchool(
        schoolId: $this->school->id,
        operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
            'ministry_id' => $this->ministry->id,
            'school_id' => $this->school->id,
            'students_active_count' => 120,
            'attendance_rate' => 0.91,
            'avg_mark' => 4.2,
        ]),
    );

    $payload = app(MinistrySchoolDashboardReader::class)->read(
        officialUserId: $this->official->id,
        ministryId: $this->ministry->id,
        schoolId: $this->school->id,
    );

    expect($payload)->not->toBeNull()
        ->and($payload['students_active_count'])->toBe(120)
        ->and($payload['attendance_rate'])->toBe(0.91);
});

it('official_gets_none_for_school_outside_jurisdiction_including_aggregate_existence', function (): void {
    $foreignSchool = School::factory()->create();
    $actor = User::factory()->create();
    $this->tenant->runForSchool(
        schoolId: $foreignSchool->id,
        operation: fn () => app(ChangeSchoolJurisdiction::class)->execute(
            schoolId: $foreignSchool->id,
            newMinistryId: $this->otherMinistry->id,
            actorId: $actor->id,
            effectiveFrom: '2026-01-01',
        ),
    );
    $this->tenant->runForSchool(
        schoolId: $foreignSchool->id,
        operation: fn () => GovMinistrySchoolStatsDaily::factory()->create([
            'ministry_id' => $this->otherMinistry->id,
            'school_id' => $foreignSchool->id,
            'students_active_count' => 200,
        ]),
    );

    $payload = app(MinistrySchoolDashboardReader::class)->read(
        officialUserId: $this->official->id,
        ministryId: $this->ministry->id,
        schoolId: $foreignSchool->id,
    );

    expect($payload)->toBeNull();
});

it('official_sees_none_for_student_teacher_and_parent_personally', function (): void {
    $jurisdiction = app(MinistryJurisdiction::class);

    foreach ([
        MinistryVisibilityTarget::Student,
        MinistryVisibilityTarget::Teacher,
        MinistryVisibilityTarget::Parent,
    ] as $target) {
        expect($jurisdiction->seeLevel(target: $target, schoolInJurisdiction: true))
            ->toBe(MinistrySeeLevel::None);
    }
});

it('revoked_membership_does_not_resolve_role_immediately', function (): void {
    $membership = MinistryStaff::query()
        ->where('user_id', $this->official->id)
        ->where('ministry_id', $this->ministry->id)
        ->firstOrFail();

    app(TenantContext::class)->runPlatform(fn () => app(RevokeMinistryMembership::class)->execute(
        membership: $membership,
        revokedAt: now()->subDay()->toDateString(),
    ));

    app(MinistryContextRunner::class)->runForMinistry(
        userId: $this->official->id,
        ministryId: $this->ministry->id,
        operation: function (): void {
            $permissions = app(PermissionResolverInterface::class)
                ->forUser(user: $this->official, panelId: 'gov')
                ->keys();
            expect($permissions)->toBe([]);
        },
    );
});

it('role_permission_catalog_is_read_only_gov_view_subset', function (): void {
    $role = new MinistryOfficialRole;
    foreach ($role->permissions() as $permission) {
        $key = 'gov.'.$permission->value;
        expect(GovPermissionCatalog::isAllowedKey($key))->toBeTrue();
    }

    expect(GovPermissionCatalog::isAllowedKey('gov.schools.update'))->toBeFalse();
});

it('grant_membership_writes_audit_log_on_create', function (): void {
    $user = User::factory()->create();
    $actor = User::factory()->create();

    app(GrantMinistryMembership::class)->execute(
        userId: $user->id,
        ministryId: $this->ministry->id,
        actorId: $actor->id,
    );

    expect(app(TenantContext::class)->runPlatform(fn (): bool => AuditLog::query()
        ->where('action', 'government.ministry_membership.granted')
        ->where('object_type', 'idt_ministry_staff')
        ->exists()))->toBeTrue();
});

it('membership_resolver_honours_revoked_at_predicate', function (): void {
    $membership = MinistryStaff::factory()->create([
        'user_id' => User::factory()->create()->id,
        'ministry_id' => $this->ministry->id,
        'is_active' => false,
        'revoked_at' => now()->subDay()->toDateString(),
    ]);

    $source = app(MinistryContextualRoleGrantSource::class);
    expect($source->membershipGrantsRole(membership: $membership))->toBeFalse();
});
