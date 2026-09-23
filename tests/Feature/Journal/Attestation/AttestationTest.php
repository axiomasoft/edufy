<?php

declare(strict_types=1);

use Contingent\Contracts\GiaAdmission as GiaAdmissionPort;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Journal\Domain\Models\AcademicDebt;
use Journal\Domain\Models\AcademicDebtAttempt;
use Journal\Domain\Models\GiaAdmission;
use Journal\Domain\Models\GiaResult;
use Platform\Contracts\DataLifecycleRegistry;
use Platform\Contracts\TenantContext;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\ClassGroup;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\Discipline;
use SchoolOrg\Domain\Models\School;

it('publishes a fail-closed GIA admission predicate backed by journal rows', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);

        expect(app(GiaAdmissionPort::class)->isAdmitted(studentId: $student->id, academicYearId: $year->id, level: 'basic_general'))->toBeFalse();

        GiaAdmission::factory()->admitted()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id]);

        expect(app(GiaAdmissionPort::class)->isAdmitted(studentId: $student->id, academicYearId: $year->id, level: 'basic_general'))->toBeTrue();
    });
});

it('rejects a GIA admission without the canonical prerequisites', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);

        expect(fn () => GiaAdmission::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id, 'status' => 'admitted']))->toThrow(QueryException::class);
    });
});

it('registers all attestation carriers in the data lifecycle registry', function (): void {
    $lifecycle = app(DataLifecycleRegistry::class);

    expect($lifecycle->erasureFor(AcademicDebt::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(AcademicDebtAttempt::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(GiaAdmission::class))->not->toBeNull()
        ->and($lifecycle->erasureFor(GiaResult::class))->not->toBeNull();
});

it('persists debt attempts and GIA results through their canonical foreign keys', function (): void {
    $school = School::factory()->create();
    $student = User::factory()->create();
    $teacher = User::factory()->create();

    app(TenantContext::class)->runForSchool(schoolId: $school->id, operation: function () use ($school, $student, $teacher): void {
        $year = AcademicYear::factory()->create(['school_id' => $school->id]);
        $group = ClassGroup::factory()->create(['school_id' => $school->id, 'academic_year_id' => $year->id]);
        $subject = ClassSubject::factory()->create(['school_id' => $school->id, 'class_id' => null, 'group_id' => $group->id, 'discipline_id' => Discipline::factory()]);
        $debt = AcademicDebt::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'class_subject_id' => $subject->id, 'academic_year_id' => $year->id, 'created_by' => $teacher->id]);
        AcademicDebtAttempt::factory()->create(['debt_id' => $debt->id, 'attempt_no' => 1]);
        $admission = GiaAdmission::factory()->admitted()->create(['school_id' => $school->id, 'student_id' => $student->id, 'academic_year_id' => $year->id]);
        GiaResult::factory()->create(['school_id' => $school->id, 'student_id' => $student->id, 'admission_id' => $admission->id, 'discipline_id' => $subject->discipline_id]);

        expect(AcademicDebtAttempt::query()->where(column: 'debt_id', operator: '=', value: $debt->id)->count())->toBe(1)
            ->and(GiaResult::query()->where(column: 'admission_id', operator: '=', value: $admission->id)->count())->toBe(1);
    });
});
