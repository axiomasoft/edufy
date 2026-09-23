<?php

declare(strict_types=1);

use Contingent\Domain\Models\SchoolEnrollment;
use Identity\Database\Factories\UserRecords;

require_once __DIR__.'/bootstrap.php';

it('inv92 rejects overlapping active school episodes and permits re-enrollment after left', function (): void {
    $school = invariantSchool();
    $activeStudent = UserRecords::create();
    $returnedStudent = UserRecords::create();

    $episode = fn (string $studentId, string $status, ?string $leftAt = null): array => [
        'student_id' => $studentId,
        'school_id' => invariantModelKey($school),
        'status' => $status,
        'education_form' => 'full_time',
        'entry_basis' => 'initial',
        'enrolled_at' => now()->toDateString(),
        'left_at' => $leftAt,
    ];

    invariantRunForSchool($school, function () use ($activeStudent, $episode): void {
        SchoolEnrollment::query()->create($episode(invariantModelKey($activeStudent), 'active'));
    });

    invariantRunForSchool($school, function () use ($activeStudent, $episode): void {
        invariantExpectQueryException(fn () => SchoolEnrollment::query()->create(
            $episode(invariantModelKey($activeStudent), 'academic_leave'),
        ));
    });

    invariantRunForSchool($school, function () use ($returnedStudent, $episode): void {
        SchoolEnrollment::query()->create(
            $episode(invariantModelKey($returnedStudent), 'left', now()->subDay()->toDateString()),
        );
        SchoolEnrollment::query()->create($episode(invariantModelKey($returnedStudent), 'active'));

        expect(SchoolEnrollment::query()
            ->where('student_id', invariantModelKey($returnedStudent))
            ->count())->toBe(2);
    });
});
