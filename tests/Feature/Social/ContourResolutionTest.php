<?php

declare(strict_types=1);

use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Application\Resolvers\ContourResolver;

uses(RefreshDatabase::class);
require_once __DIR__.'/support.php';

describe('ContourResolver', function (): void {
    it('includes historical class members in the class contour audience', function (): void {
        socialUseFakeDriver();

        $school = School::factory()->create();
        $activeStudent = User::factory()->create()->id;
        $historicalStudent = User::factory()->create()->id;
        $teacher = User::factory()->create()->id;
        $parent = User::factory()->create()->id;

        socialRunForSchool(schoolId: $school->id, operation: function () use ($school, $activeStudent, $historicalStudent, $teacher, $parent): void {
            $year = AcademicYear::factory()->create(['school_id' => $school->id]);
            $class = SchoolClass::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);

            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'student_id' => $activeStudent,
                'is_active' => true,
                'left_at' => null,
            ]);
            StudentEnrollment::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'student_id' => $historicalStudent,
                'is_active' => false,
                'left_at' => now()->toDateString(),
            ]);
            ClassSubject::factory()->create([
                'school_id' => $school->id,
                'class_id' => $class->id,
                'group_id' => null,
                'teacher_id' => $teacher,
                'discipline_id' => Discipline::factory(),
            ]);
            ParentLink::factory()->create(['parent_id' => $parent, 'student_id' => $activeStudent]);

            $audience = app(ContourResolver::class)->classAudience(classId: $class->id);

            expect($audience)->not->toBeEmpty()
                ->and($audience)->toContain($activeStudent, $historicalStudent, $teacher, $parent);
        });
    });
});
