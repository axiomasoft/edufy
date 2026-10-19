<?php

declare(strict_types=1);

namespace Clubs\Presentation\Console;

use Clubs\Domain\Detectors\DoubleActiveMembershipDetector;
use Clubs\Domain\Detectors\DuplicateSessionDetector;
use Clubs\Domain\Detectors\OverlappingScheduleDetector;
use Clubs\Domain\Detectors\StatusFlagMismatchDetector;
use Clubs\Domain\Detectors\WrongVerificationPointerDetector;
use Clubs\Infrastructure\Composition\AcademyAdmission;
use Clubs\Infrastructure\Detectors\MinorWithoutParentApprovalDetector;
use Clubs\Infrastructure\Detectors\OrphanSchoolMembershipDetector;
use Clubs\Infrastructure\Detectors\SessionOnExcludedDayDetector;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Console\Command;

final class RunClubDetectorsCommand extends Command
{
    protected $signature = 'clubs:detectors {--dry-run : Execute every detector and emit its findings without changing data}';

    protected $description = 'Find violations in club memberships, staff vetting, schedules and sessions.';

    public function handle(
        DoubleActiveMembershipDetector|\Closure|null $doubleActiveMembership = null,
        StatusFlagMismatchDetector|\Closure|null $statusFlagMismatch = null,
        MinorWithoutParentApprovalDetector|\Closure|null $minorWithoutParentApproval = null,
        WrongVerificationPointerDetector|\Closure|null $wrongVerificationPointer = null,
        DuplicateSessionDetector|\Closure|null $duplicateSessions = null,
        SessionOnExcludedDayDetector|\Closure|null $sessionsOnExcludedDays = null,
        OverlappingScheduleDetector|\Closure|null $overlappingSchedules = null,
        OrphanSchoolMembershipDetector|\Closure|null $orphanSchoolMembership = null,
        TenantContext|\Closure|null $tenant = null,
    ): int {
        AcademyAdmission::require('academy.detectors.run');
        $doubleActiveMembership = AcademyAdmission::resolve($doubleActiveMembership, DoubleActiveMembershipDetector::class);
        $statusFlagMismatch = AcademyAdmission::resolve($statusFlagMismatch, StatusFlagMismatchDetector::class);
        $minorWithoutParentApproval = AcademyAdmission::resolve($minorWithoutParentApproval, MinorWithoutParentApprovalDetector::class);
        $wrongVerificationPointer = AcademyAdmission::resolve($wrongVerificationPointer, WrongVerificationPointerDetector::class);
        $duplicateSessions = AcademyAdmission::resolve($duplicateSessions, DuplicateSessionDetector::class);
        $sessionsOnExcludedDays = AcademyAdmission::resolve($sessionsOnExcludedDays, SessionOnExcludedDayDetector::class);
        $overlappingSchedules = AcademyAdmission::resolve($overlappingSchedules, OverlappingScheduleDetector::class);
        $orphanSchoolMembership = AcademyAdmission::resolve($orphanSchoolMembership, OrphanSchoolMembershipDetector::class);
        $tenant = AcademyAdmission::resolve($tenant, TenantContext::class);
        $findings = $tenant->runFor(TenantKey::platform(), operation: fn (): array => [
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
