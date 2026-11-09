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
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\SchoolStaff;
use Contingent\Domain\Models\StudentEnrollment;
use Contingent\Domain\Models\StudentTransfer;
use SchoolOrg\Tests\Support\CanonicalAccount as User;

require_once dirname(__DIR__, 6).'/modules/school/Contingent/tests/Invariants/bootstrap.php';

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

it('treats completed transfers as historical endpoint facts', function (): void {
    $a = invariantSchool();
    $b = invariantSchool();
    $c = invariantSchool();
    $student = User::factory()->create();
    $otherStudent = User::factory()->create();
    $actor = User::factory()->create();

    $aEpisode = invariantRunForSchool($a, fn (): SchoolEnrollment => SchoolEnrollment::factory()->create([
        'student_id' => invariantModelKey($student),
        'school_id' => invariantModelKey($a),
        'status' => 'left',
        'left_at' => '2026-09-15',
    ]));
    $bEpisode = invariantRunForSchool($b, fn (): SchoolEnrollment => SchoolEnrollment::factory()->create([
        'student_id' => invariantModelKey($student),
        'school_id' => invariantModelKey($b),
        'status' => 'left',
        'left_at' => '2026-10-01',
    ]));
    $cEpisode = invariantRunForSchool($c, fn (): SchoolEnrollment => SchoolEnrollment::factory()->create([
        'student_id' => invariantModelKey($student),
        'school_id' => invariantModelKey($c),
    ]));
    $foreignEpisode = invariantRunForSchool($c, fn (): SchoolEnrollment => SchoolEnrollment::factory()->create([
        'student_id' => invariantModelKey($otherStudent),
        'school_id' => invariantModelKey($c),
    ]));

    $externalInbound = invariantRunForSchool($b, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => null,
        'to_school_id' => invariantModelKey($b),
        'from_enrollment_id' => null,
        'to_enrollment_id' => invariantModelKey($bEpisode),
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $externalOutbound = invariantRunForSchool($a, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => invariantModelKey($a),
        'to_school_id' => null,
        'from_enrollment_id' => invariantModelKey($aEpisode),
        'to_enrollment_id' => null,
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $aToB = invariantRunForSchool($a, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => invariantModelKey($a),
        'to_school_id' => invariantModelKey($b),
        'from_enrollment_id' => invariantModelKey($aEpisode),
        'to_enrollment_id' => invariantModelKey($bEpisode),
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $bToC = invariantRunForSchool($b, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => invariantModelKey($b),
        'to_school_id' => invariantModelKey($c),
        'from_enrollment_id' => invariantModelKey($bEpisode),
        'to_enrollment_id' => invariantModelKey($cEpisode),
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $missingRecipient = invariantRunForSchool($a, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => invariantModelKey($a),
        'to_school_id' => invariantModelKey($b),
        'from_enrollment_id' => invariantModelKey($aEpisode),
        'to_enrollment_id' => null,
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $foreignStudent = invariantRunForSchool($a, fn (): StudentTransfer => StudentTransfer::factory()->create([
        'student_id' => invariantModelKey($student),
        'from_school_id' => invariantModelKey($a),
        'to_school_id' => invariantModelKey($c),
        'from_enrollment_id' => invariantModelKey($aEpisode),
        'to_enrollment_id' => invariantModelKey($foreignEpisode),
        'initiated_by' => invariantModelKey($actor),
        'status' => 'completed',
    ]));
    $findings = invariantRunAsPlatform(fn (): array => [
        'incomplete' => app(IncompleteTransferDetector::class)->ids(),
        'mismatch' => app(CoordinatorMembershipMismatchDetector::class)->transferIds(),
    ]);

    expect($findings['incomplete'])->toBe([invariantModelKey($missingRecipient), invariantModelKey($foreignStudent)])
        ->and($findings['mismatch'])->toBe([invariantModelKey($missingRecipient), invariantModelKey($foreignStudent)])
        ->and($findings['incomplete'])->not->toContain(invariantModelKey($externalInbound))
        ->and($findings['incomplete'])->not->toContain(invariantModelKey($externalOutbound))
        ->and($findings['incomplete'])->not->toContain(invariantModelKey($aToB))
        ->and($findings['mismatch'])->not->toContain(invariantModelKey($externalInbound))
        ->and($findings['mismatch'])->not->toContain(invariantModelKey($externalOutbound))
        ->and($findings['mismatch'])->not->toContain(invariantModelKey($aToB))
        ->and($findings['mismatch'])->not->toContain(invariantModelKey($bToC));
});
