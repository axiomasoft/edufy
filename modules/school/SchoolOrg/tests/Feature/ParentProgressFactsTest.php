<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Application\ParentProgress\ResolveParentProgressScope;
use SchoolOrg\Contracts\ParentProgressVisibilityPort;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('binds fail-closed UnavailableParentProgressVisibility by default in SchoolOrgServiceProvider', function (): void {
    $school = School::factory()->create(['is_active' => true]);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        expect(fn () => app(ResolveParentProgressScope::class)->resolve('p1', 's1', $school->id))
            ->toThrow(CapabilityUnavailable::class);
    });
});

it('resolves school-scoped parent progress classes and disciplines from PG16 under repeatable-read snapshot', function (): void {
    $school = School::factory()->create(['is_active' => true]);
    $discipline = Discipline::factory()->create(['name' => 'Алгебра', 'is_active' => true]);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $discipline): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id, 'is_current' => true]);
        $class = SchoolClass::factory()->create([
            'school_id' => $school->id,
            'academic_year_id' => $year->id,
            'name' => '7А',
            'grade' => 7,
            'is_active' => true,
        ]);

        app()->instance(ParentProgressVisibilityPort::class, new class($class->id) implements ParentProgressVisibilityPort
        {
            public function __construct(private readonly string $classId) {}

            public function authorizeParentProgressScope(
                string $guardianId,
                string $childId,
                string $schoolId,
                string $purpose = 'school.parent_progress.read',
            ): array {
                return [
                    'allowed' => true,
                    'visibility_revision' => 3,
                    'class_ids' => [$this->classId],
                    'consent_verified' => true,
                    'reason' => null,
                ];
            }
        });

        ClassSubject::query()->create([
            'school_id' => $school->id,
            'class_id' => $class->id,
            'discipline_id' => $discipline->id,
            'ai_enabled' => true,
        ]);

        $scope = app(ResolveParentProgressScope::class)->resolve(
            guardianId: (string) Str::uuid7(),
            childId: (string) Str::uuid7(),
            schoolId: $school->id,
        );

        expect($scope['school_id'])->toBe($school->id)
            ->and($scope['visibility_revision'])->toBe(3)
            ->and($scope['classes'])->toHaveCount(1)
            ->and($scope['classes'][0]['name'])->toBe('7А')
            ->and($scope['disciplines'])->toBe([$discipline->id => 'Алгебра']);
    });
});
