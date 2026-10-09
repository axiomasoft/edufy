<?php

declare(strict_types=1);

use Contingent\Domain\Models\StudentEnrollment;
use Identity\Database\Factories\UserRecords;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;

require_once __DIR__.'/bootstrap.php';

it('inv75 rejects a second active class enrollment in one school', function (): void {
    [$school, $firstClass] = invariantSchoolAndClass();
    $secondClass = invariantClassInSchool($school);
    [$anotherSchool, $anotherClass] = invariantSchoolAndClass();
    $student = UserRecords::create();

    $enrollment = fn (SchoolClass $class, School $school): array => [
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
