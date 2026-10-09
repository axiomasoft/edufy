<?php

declare(strict_types=1);

use AzGuard\AzGuardManager;
use AzGuard\Context\AuthorizationContextManager;
use AzGuard\Contracts\PermissionLayer;
use AzGuard\Contracts\PermissionResolverInterface;
use AzGuard\Registry\Values\PermissionSet;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Database\Seeders\DatabaseSeeder;
use Identity\Application\Authorization\SchoolContextException;
use Identity\Contracts\SchoolContextResolver;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Authorization\DirectorRole;
use Identity\Infrastructure\Authorization\HomeroomTeacherRole;
use Identity\Infrastructure\Authorization\MembershipRoleSource;
use Identity\Infrastructure\Authorization\MethodistRole;
use Identity\Infrastructure\Authorization\ParentRole;
use Identity\Infrastructure\Authorization\SchoolAdminRole;
use Identity\Infrastructure\Authorization\StudentRole;
use Identity\Infrastructure\Authorization\TeacherRole;
use Illuminate\Support\Str;
use Identity\Application\Ports\Platform\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Tests\Support\EnrollmentFixture;

beforeEach(function (): void {
    $this->schools = [School::factory()->create()->id, School::factory()->create()->id];
    $this->student = User::factory()->create();
    foreach ($this->schools as $school) {
        app(TenantContext::class)->runForSchool(schoolId: $school, operation: fn () => SchoolEnrollment::factory()->create(['school_id' => $school, 'student_id' => $this->student->id]));
    }
});
it('requires explicit context even for one or multiple active memberships and refuses foreign schools', function (): void {
    $resolver = app(SchoolContextResolver::class);
    expect($resolver->availableSchools($this->student->id))->toEqualCanonicalizing($this->schools);
    try {
        $resolver->resolve(userId: $this->student->id, explicitSchoolId: null);
        test()->fail('implicit school accepted');
    } catch (SchoolContextException $e) {
        expect($e->reason)->toBe('school-context-required');
    }
    expect($resolver->resolve(userId: $this->student->id, explicitSchoolId: $this->schools[1]))->toBe($this->schools[1]);
    $outsider = User::factory()->create();
    expect(fn () => $resolver->resolve(userId: $outsider->id, explicitSchoolId: $this->schools[0]))->toThrow(SchoolContextException::class);
    app(TenantContext::class)->runForSchool(schoolId: $this->schools[1], operation: fn () => EnrollmentFixture::run(fn () => SchoolEnrollment::query()->delete()));
    expect(fn () => $resolver->resolve(userId: $this->student->id, explicitSchoolId: null))->toThrow(SchoolContextException::class);
});
it('derives parent, staff, both enrollment grains and entity homeroom roles per school', function (): void {
    $parent = User::factory()->create();
    ParentLink::factory()->create(['parent_id' => $parent->id, 'student_id' => $this->student->id]);
    $teacher = User::factory()->create();
    $classStudent = User::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $this->schools[0], operation: function () use ($teacher, $classStudent): void {
        $staff = SchoolStaff::factory()->create(['school_id' => $this->schools[0], 'user_id' => $teacher->id, 'position' => 'teacher']);
        $year = AcademicYear::factory()->create(['school_id' => $this->schools[0]]);
        $class = SchoolClass::factory()->create(['school_id' => $this->schools[0], 'academic_year_id' => $year->id, 'homeroom_staff_id' => $staff->id]);
        $this->classId = $class->id;
        StudentEnrollment::factory()->create(['student_id' => $classStudent->id, 'class_id' => $class->id, 'school_id' => $this->schools[0]]);
        foreach (['admin' => SchoolAdminRole::class, 'director' => DirectorRole::class, 'methodist' => MethodistRole::class] as $position => $role) {
            $user = User::factory()->create();
            SchoolStaff::factory()->create(['school_id' => $this->schools[0], 'user_id' => $user->id, 'position' => $position]);
            expect(app(MembershipRoleSource::class)->roles($user->id))->toBe([$role]);
        }
    });
    $resolver = app(SchoolContextResolver::class);
    foreach ([$this->student->id => StudentRole::class, $classStudent->id => StudentRole::class, $parent->id => ParentRole::class, $teacher->id => TeacherRole::class] as $userId => $role) {
        $resolver->runForSchool(userId: $userId, schoolId: $this->schools[0], operation: fn () => expect(app(MembershipRoleSource::class)->roles($userId))->toContain($role));
    }
    $resolver->runForSchool(userId: $teacher->id, schoolId: $this->schools[0], operation: function () use ($teacher): void {
        expect(app(MembershipRoleSource::class)->roles(userId: $teacher->id, classId: $this->classId))->toBe([HomeroomTeacherRole::class]);
        expect(app(MembershipRoleSource::class)->roles(userId: $teacher->id, classId: (string) Str::uuid()))->toBe([]);
    });
    expect($resolver->availableSchools($parent->id))->toEqualCanonicalizing($this->schools);
    app(TenantContext::class)->runForSchool(schoolId: $this->schools[1], operation: fn () => expect(app(MembershipRoleSource::class)->roles($teacher->id))->toBe([]));
});
it('resolves catalogued membership permissions in an explicit school context', function (): void {
    $admin = User::factory()->create();
    app(TenantContext::class)->runForSchool(schoolId: $this->schools[0], operation: fn () => SchoolStaff::factory()->create([
        'school_id' => $this->schools[0],
        'user_id' => $admin->id,
        'position' => 'Admin',
    ]));

    app(SchoolContextResolver::class)->runForSchool(userId: $admin->id, schoolId: $this->schools[0], operation: function () use ($admin): void {
        expect(app(PermissionResolverInterface::class)->forUser(user: $admin, panelId: 'app')->keys())
            ->toContain('app.contingent.documents.read', 'app.contingent.vetting.review', 'app.contingent.transfer.manage', 'app.contingent.transfer.complete', 'app.contingent.transfer.notify');
    });
});
it('restores tenant, role and permission state across A then exception then B then no context', function (): void {
    $resolver = app(SchoolContextResolver::class);
    $permissions = app(PermissionResolverInterface::class);
    $contexts = app(AuthorizationContextManager::class);
    try {
        $resolver->runForSchool(userId: $this->student->id, schoolId: $this->schools[0], operation: function () use ($permissions): void {
            expect(app(MembershipRoleSource::class)->roles($this->student->id))->toBe([StudentRole::class]);
            $permissions->forUser(user: $this->student, panelId: 'app');
            throw new RuntimeException('worker fixture');
        });
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toBe('worker fixture');
    }
    expect($contexts->current('app'))->toBeNull();
    expect(fn () => app(TenantContext::class)->schoolId())->toThrow(LogicException::class);
    $resolver->runForSchool(userId: $this->student->id, schoolId: $this->schools[1], operation: function () use ($permissions): void {
        expect(app(TenantContext::class)->schoolId())->toBe($this->schools[1]);
        expect(app(PermissionLayer::class)->cacheDiscriminator('app'))->toContain($this->schools[1]);
        expect($permissions->forUser(user: $this->student, panelId: 'app')->keys())->toBe([]);
    });
    expect($contexts->current('app'))->toBeNull();
    expect($permissions->forUser(user: $this->student, panelId: 'app')->keys())->toBe([]);
});
it('resolves a real seeded settings cascade for both schools without leaking cache state', function (): void {
    $this->seed(DatabaseSeeder::class);
    $settings = app(SettingsPort::class);
    $resolver = app(SchoolContextResolver::class);
    $key = 'idt.child_account_creation_mode';
    foreach ($this->schools as $i => $school) {
        $value = $i === 0 ? 'admin_only' : 'parent_self_service';
        $resolver->runForSchool(userId: $this->student->id, schoolId: $school, operation: function () use ($settings, $key, $school, $value): void {
            $settings->put(key: $key, level: 'school', scopeId: $school, value: $value);
            expect($settings->resolve($key))->toBe($value);
        });
    }
    foreach ($this->schools as $i => $school) {
        $resolver->runForSchool(userId: $this->student->id, schoolId: $school, operation: fn () => expect($settings->resolve($key))->toBe($i === 0 ? 'admin_only' : 'parent_self_service'));
    }
    app(TenantContext::class)->runPlatform(operation: fn () => expect($settings->resolve($key))->toBe('hybrid'));
    expect(fn () => $settings->resolve($key))->toThrow(LogicException::class);
});
it('registers four panels and makes platform admission explicit without wildcard permissions', function (): void {
    expect(array_keys(app(AzGuardManager::class)->getPanels()))->toEqualCanonicalizing(['app', 'admin', 'api', 'gov']);
    expect(config('az-guard.default_panel'))->toBeNull();
    $admin = User::factory()->create(['is_platform_admin' => true]);
    $layer = app(PermissionLayer::class);
    expect($layer->apply(global: PermissionSet::wildcard(), user: $admin, panelId: 'admin')->keys())->toBe([]);
    app(TenantContext::class)->runPlatform(operation: fn () => expect($layer->apply(global: PermissionSet::wildcard(), user: $admin, panelId: 'app')->keys())->toBe([]));
});
