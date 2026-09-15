<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Contingent\Domain\Models\StudentEnrollment;

require_once __DIR__.'/bootstrap.php';

it('inv75 rejects a second active class enrollment in one school', function (): void {
    [$school, $firstClass] = invariantSchoolAndClass();
    $secondClass = invariantClassInSchool($school);
    [$anotherSchool, $anotherClass] = invariantSchoolAndClass();
    $student = User::factory()->create();

    $enrollment = fn ($class, $school): array => [
        'student_id' => invariantModelKey($student),
        'class_id' => invariantModelKey($class),
        'school_id' => invariantModelKey($school),
        'enrolled_at' => now()->toDateString(),
        'is_active' => true,
    ];

    invariantRunForSchool($school, function () use ($enrollment, $firstClass, $school): void {
        StudentEnrollment::query()->create(attributes: $enrollment($firstClass, $school));
    });

    invariantRunForSchool($school, function () use ($enrollment, $school, $secondClass): void {
        invariantExpectQueryException(fn () => StudentEnrollment::query()->create(
            attributes: $enrollment($secondClass, $school),
        ));
    });

    invariantRunForSchool($anotherSchool, function () use ($anotherClass, $anotherSchool, $enrollment): void {
        StudentEnrollment::query()->create(attributes: $enrollment($anotherClass, $anotherSchool));
    });
});
