<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Database\Factories\UserRecords;

require_once __DIR__.'/bootstrap.php';

it('inv93 represents academic leave without closing the school enrollment', function (): void {
    [$school, $class] = invariantSchoolAndClass();
    $student = UserRecords::create();

    invariantRunForSchool($school, function () use ($school, $class, $student): void {
        SchoolEnrollment::query()->create([
            'student_id' => invariantModelKey($student),
            'school_id' => invariantModelKey($school),
            'status' => 'academic_leave',
            'education_form' => 'full_time',
            'entry_basis' => 'initial',
            'enrolled_at' => now()->subMonth()->toDateString(),
        ]);
        StudentEnrollment::query()->create([
            'student_id' => invariantModelKey($student),
            'class_id' => invariantModelKey($class),
            'school_id' => invariantModelKey($school),
            'enrolled_at' => now()->subMonth()->toDateString(),
            'left_at' => now()->toDateString(),
            'left_reason' => 'academic_leave',
            'is_active' => false,
        ]);

        $schoolEnrollment = SchoolEnrollment::query()
            ->where('student_id', invariantModelKey($student))
            ->firstOrFail(['status', 'left_at']);

        expect($schoolEnrollment->status->value)->toBe('academic_leave')
            ->and($schoolEnrollment->left_at)->toBeNull();
    });
});
