<?php

declare(strict_types=1);

use Identity\Domain\Models\User;
use Contingent\Domain\Models\SchoolEnrollment;

require_once __DIR__.'/bootstrap.php';

it('inv74 permits active school episodes for the same student in different schools', function (): void {
    $firstSchool = invariantSchool();
    $secondSchool = invariantSchool();
    $student = User::factory()->create();

    foreach ([$firstSchool, $secondSchool] as $school) {
        invariantRunForSchool($school, function () use ($school, $student): void {
            SchoolEnrollment::query()->create([
            'student_id' => invariantModelKey($student),
            'school_id' => invariantModelKey($school),
            'status' => 'active',
            'education_form' => 'full_time',
            'entry_basis' => 'initial',
            'enrolled_at' => now()->toDateString(),
            ]);
        });
    }

    $episodes = array_sum(array_map(
        fn ($school): int => invariantRunForSchool($school, fn (): int => SchoolEnrollment::query()
            ->where('student_id', invariantModelKey($student))
            ->where('status', 'active')
            ->count()),
        [$firstSchool, $secondSchool],
    ));

    expect($episodes)->toBe(2);
});
