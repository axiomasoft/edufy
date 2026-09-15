<?php

declare(strict_types=1);

use Contingent\Domain\Detectors\CoordinatorMembershipMismatchDetector;
use Contingent\Domain\Detectors\DoubleActiveEpisodeDetector;
use Contingent\Domain\Detectors\DuplicateVerificationDetector;
use Contingent\Domain\Detectors\IncompleteTransferDetector;
use Contingent\Domain\Detectors\LeaveRosterLeakDetector;
use Contingent\Domain\Detectors\MissingTenantScopeDetector;
use Contingent\Domain\Detectors\MultipleOpenLeavesDetector;
use Contingent\Domain\Detectors\OrphanClassEnrollmentsDetector;
use Contingent\Domain\Detectors\StatusFlagMismatchDetector;
use Contingent\Domain\Detectors\UnverifiedActiveStaffDetector;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Identity\Domain\Models\User;

require_once __DIR__.'/../../../../Modules/Contingent/tests/Invariants/bootstrap.php';

it('runs all ten transition detectors and returns deliberately corrupted rows', function (): void {
    [$school, $class] = invariantSchoolAndClass();
    $student = User::factory()->create();
    $staffUser = User::factory()->create();
    $staff = invariantRunForSchool($school, fn (): SchoolStaff => SchoolStaff::factory()->create([
        'school_id' => invariantModelKey($school),
        'user_id' => invariantModelKey($staffUser),
        'is_active' => true,
    ]));

    $orphan = invariantRunForSchool($school, fn (): StudentEnrollment => StudentEnrollment::query()->create([
        'student_id' => invariantModelKey($student),
        'class_id' => invariantModelKey($class),
        'school_id' => invariantModelKey($school),
        'enrolled_at' => now()->toDateString(),
        'is_active' => true,
    ]));

    $findings = invariantRunAsPlatform(fn (): array => [
        'orphan' => app(OrphanClassEnrollmentsDetector::class)->ids(),
        'double_episode' => app(DoubleActiveEpisodeDetector::class)->ids(),
        'status_mismatch' => app(StatusFlagMismatchDetector::class)->classEnrollmentIds(),
        'open_leaves' => app(MultipleOpenLeavesDetector::class)->enrollmentIds(),
        'incomplete_transfer' => app(IncompleteTransferDetector::class)->ids(),
        'coordinator_mismatch' => app(CoordinatorMembershipMismatchDetector::class)->transferIds(),
        'leave_roster_leak' => app(LeaveRosterLeakDetector::class)->classEnrollmentIds(),
        'unverified_staff' => app(UnverifiedActiveStaffDetector::class)->schoolStaffIds(),
        'duplicate_verification' => app(DuplicateVerificationDetector::class)->schoolStaffIds(),
        'missing_tenant_scope' => app(MissingTenantScopeDetector::class)->tableNames(),
    ]);

    expect($findings['orphan'])->toBe([invariantModelKey($orphan)])
        ->and($findings['unverified_staff'])->toBe([invariantModelKey($staff)])
        ->and($findings['double_episode'])->toBe([])
        ->and($findings['status_mismatch'])->toBe([])
        ->and($findings['open_leaves'])->toBe([])
        ->and($findings['incomplete_transfer'])->toBe([])
        ->and($findings['coordinator_mismatch'])->toBe([])
        ->and($findings['leave_roster_leak'])->toBe([])
        ->and($findings['duplicate_verification'])->toBe([])
        ->and($findings['missing_tenant_scope'])->toBe([]);
});
