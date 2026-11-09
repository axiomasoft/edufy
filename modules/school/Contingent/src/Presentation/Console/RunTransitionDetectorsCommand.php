<?php

declare(strict_types=1);

namespace Contingent\Presentation\Console;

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
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class RunTransitionDetectorsCommand extends Command
{
    protected $signature = 'contingent:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find violations in enrollment transitions, membership and staff vetting.';

    public function handle(
        OrphanClassEnrollmentsDetector $orphanClassEnrollments,
        DoubleActiveEpisodeDetector $doubleActiveEpisodes,
        StatusFlagMismatchDetector $statusFlagMismatch,
        MultipleOpenLeavesDetector $multipleOpenLeaves,
        IncompleteTransferDetector $incompleteTransfers,
        CoordinatorMembershipMismatchDetector $coordinatorMembershipMismatch,
        LeaveRosterLeakDetector $leaveRosterLeak,
        UnverifiedActiveStaffDetector $unverifiedActiveStaff,
        DuplicateVerificationDetector $duplicateVerification,
        MissingTenantScopeDetector $missingTenantScope,
        TenantContext $tenant,
    ): int {
        $findings = $tenant->runFor(TenantKey::platform(), operation: fn (): array => [
            'orphan_class_enrollments' => $orphanClassEnrollments->ids(),
            'double_active_school_episodes' => $doubleActiveEpisodes->ids(),
            'status_flag_mismatches' => $statusFlagMismatch->classEnrollmentIds(),
            'multiple_open_leaves' => $multipleOpenLeaves->enrollmentIds(),
            'incomplete_transfers' => $incompleteTransfers->ids(),
            'coordinator_membership_mismatches' => $coordinatorMembershipMismatch->transferIds(),
            'leave_roster_leaks' => $leaveRosterLeak->classEnrollmentIds(),
            'unverified_active_staff' => $unverifiedActiveStaff->schoolStaffIds(),
            'duplicate_verifications' => $duplicateVerification->schoolStaffIds(),
            'missing_tenant_scope' => $missingTenantScope->tableNames(),
        ]);

        $this->line(json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
