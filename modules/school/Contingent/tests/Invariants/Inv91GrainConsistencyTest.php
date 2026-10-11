<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Database\Factories\UserRecords;
use Illuminate\Database\Eloquent\Builder;

require_once __DIR__.'/bootstrap.php';

require_once __DIR__.'/../Feature/Enrollment/bootstrap.php';

it('inv91 activation enforces matching grains and denies orphan creation outside the service', function (): void {
    $f = enrollmentFixture();
    $result = activateEnrollmentFixture($f);
    app(TenantContext::class)->runFor(new TenantKey('school', $f['school']->id), function () use ($f, $result): void {
        $class = StudentEnrollment::query()->findOrFail($result->classEnrollmentId);
        $school = SchoolEnrollment::query()->findOrFail($result->enrollmentId);
        expect($class->student_id)->toBe($school->student_id)->and($class->school_id)->toBe($school->school_id);
        expect(fn () => StudentEnrollment::query()->create(['student_id' => $f['student']->id, 'school_id' => $f['school']->id, 'class_id' => $f['class']->id, 'enrolled_at' => now()->toDateString()]))->toThrow(LogicException::class, 'enrollment-write-outside-named-edge');
    });
});

/** Контролируемая нарушенная DDL-фикстура доказывает работоспособность детектора. */
it('inv91 detector returns zero for matching grains and finds an orphaned active class grain', function (): void {
    [$validSchool, $validClass] = invariantSchoolAndClass();
    [$brokenSchool, $brokenClass] = invariantSchoolAndClass();
    $validStudent = UserRecords::create();
    $brokenStudent = UserRecords::create();

    invariantRunForSchool($validSchool, function () use ($validSchool, $validClass, $validStudent): void {
        SchoolEnrollment::query()->create([
            'student_id' => invariantModelKey($validStudent),
            'school_id' => invariantModelKey($validSchool),
            'status' => 'academic_leave',
            'education_form' => 'full_time',
            'entry_basis' => 'initial',
            'enrolled_at' => now()->toDateString(),
        ]);
        StudentEnrollment::query()->create([
            'student_id' => invariantModelKey($validStudent),
            'class_id' => invariantModelKey($validClass),
            'school_id' => invariantModelKey($validSchool),
            'enrolled_at' => now()->toDateString(),
            'is_active' => true,
        ]);
    });

    $violations = fn (): Builder => StudentEnrollment::query()
        ->where('is_active', true)
        ->whereNotExists(
            SchoolEnrollment::query()
                ->selectRaw('1')
                ->whereColumn('idt_school_enrollments.student_id', 'idt_student_enrollments.student_id')
                ->whereColumn('idt_school_enrollments.school_id', 'idt_student_enrollments.school_id')
                ->whereIn(column: 'status', values: ['active', 'academic_leave']),
        );

    invariantRunForSchool($validSchool, function () use ($violations): void {
        expect($violations()->get())->toHaveCount(0);
    });

    invariantRunForSchool($brokenSchool, function () use ($brokenStudent, $brokenClass, $brokenSchool): void {
        StudentEnrollment::query()->create([
            'student_id' => invariantModelKey($brokenStudent),
            'class_id' => invariantModelKey($brokenClass),
            'school_id' => invariantModelKey($brokenSchool),
            'enrolled_at' => now()->toDateString(),
            'is_active' => true,
        ]);
    });

    invariantRunForSchool($brokenSchool, function () use ($violations): void {
        expect($violations()->get())->not->toBeEmpty();
    });
});
