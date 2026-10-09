<?php

declare(strict_types=1);

use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Edufy\Kernel\Tenancy\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Application\Resolvers\ContourResolver;

require_once __DIR__.'/support.php';

uses(RefreshDatabase::class)->group('CommunicationsInvariants');

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

describe('CommunicationsInvariants inv 35', function (): void {
    it('detector returns zero when archived class audience includes historical members', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        $school = School::factory()->create();
        $student = User::factory()->create()->id;
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'student_id' => $student,
                'is_active' => false,
                'left_at' => now()->toDateString(),
            ]);
            $audience = app(ContourResolver::class)->classAudience(classId: $class->id, includeHistorical: true);
            expect($audience)->toContain($student);
        });
    });

    it('detector returns empty audience when historical membership is excluded', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        $school = School::factory()->create();
        $student = User::factory()->create()->id;
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'student_id' => $student,
                'is_active' => false,
                'left_at' => now()->toDateString(),
            ]);
            $audience = app(ContourResolver::class)->classAudience(classId: $class->id, includeHistorical: false);
            expect($audience)->not->toContain($student);
        });
    });

    it('negative ritual: excluding historical membership empties archived class feed audience', function (): void {
        require_once base_path('modules/community/Social/tests/Feature/support.php');
        $school = School::factory()->create();
        $student = User::factory()->create()->id;
        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'student_id' => $student,
                'is_active' => false,
                'left_at' => now()->toDateString(),
            ]);
            expect(app(ContourResolver::class)->classAudience(classId: $class->id, includeHistorical: false))->toBe([]);
        });
    });
});
