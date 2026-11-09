<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceObligationPolicyUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;

/**
 * Default fail-closed production adapter for approved_obligation_and_exemption_policy (I02 M7).
 */
final class UnavailableAttendanceObligationPolicy implements AttendanceObligationPolicy
{
    public const VERSION = 'schoolorg.obligation-policy.unavailable.v1';

    public function revision(ClassTermContext $context): string
    {
        return self::VERSION.':'.$context->selection->schoolId;
    }

    public function qualifySubgroupPartition(
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        array $activeStudentsByDate,
        array $heldSessions,
        bool $requireComplete = false,
    ): array {
        if ($requireComplete) {
            throw new AttendanceObligationPolicyUnavailable('approved_obligation_and_exemption_policy_unavailable');
        }

        return ['dated_roster_intersection_and_obligation_policy_unqualified'];
    }

    public function evaluateOpportunity(
        ClassTermContext $context,
        array $session,
        string $studentId,
        array $studentLeaveIntervals,
        bool $requireComplete = false,
    ): string {
        if ($requireComplete) {
            throw new AttendanceObligationPolicyUnavailable('approved_obligation_and_exemption_policy_unavailable');
        }
        if (($session['applicability'] ?? null) === 'unresolved_cross_class_group' || $studentLeaveIntervals !== []) {
            return 'unresolved_gap';
        }

        return 'obligatory';
    }
}
