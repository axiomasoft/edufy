<?php

declare(strict_types=1);

namespace Clubs\Presentation\Console;

use Clubs\Domain\Detectors\DoubleActiveMembershipDetector;
use Clubs\Domain\Detectors\DuplicateSessionDetector;
use Clubs\Domain\Detectors\MinorWithoutParentApprovalDetector;
use Clubs\Domain\Detectors\OrphanSchoolMembershipDetector;
use Clubs\Domain\Detectors\OverlappingScheduleDetector;
use Clubs\Domain\Detectors\SessionOnExcludedDayDetector;
use Clubs\Domain\Detectors\StatusFlagMismatchDetector;
use Clubs\Domain\Detectors\WrongVerificationPointerDetector;
use Illuminate\Console\Command;
use Platform\Contracts\TenantContext;

final class RunClubDetectorsCommand extends Command
{
    protected $signature = 'clubs:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find violations in club memberships, staff vetting, schedules and sessions.';

    public function handle(
        DoubleActiveMembershipDetector $doubleActiveMembership,
        StatusFlagMismatchDetector $statusFlagMismatch,
        MinorWithoutParentApprovalDetector $minorWithoutParentApproval,
        WrongVerificationPointerDetector $wrongVerificationPointer,
        DuplicateSessionDetector $duplicateSessions,
        SessionOnExcludedDayDetector $sessionsOnExcludedDays,
        OverlappingScheduleDetector $overlappingSchedules,
        OrphanSchoolMembershipDetector $orphanSchoolMembership,
        TenantContext $tenant,
    ): int {
        $findings = $tenant->runPlatform(operation: fn (): array => [
            'double_active_memberships' => $doubleActiveMembership->ids(),
            'status_flag_mismatch_members' => $statusFlagMismatch->memberIds(),
            'status_flag_mismatch_staff' => $statusFlagMismatch->staffIds(),
            'minor_without_parent_approval' => $minorWithoutParentApproval->memberIds(),
            'wrong_verification_pointers' => $wrongVerificationPointer->staffIds(),
            'duplicate_sessions' => $duplicateSessions->sessionIds(),
            'sessions_on_excluded_days' => $sessionsOnExcludedDays->sessionIds(),
            'overlapping_schedules' => $overlappingSchedules->scheduleIds(),
            'orphan_school_memberships' => $orphanSchoolMembership->memberIds(),
        ]);

        $this->line(json_encode($findings, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
