<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceObligationPolicyUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;

/**
 * Explicit synthetic test witness for approved_obligation_and_exemption_policy (I02 M7).
 * Not a production authority or policy witness.
 */
final class SyntheticAttendanceObligationPolicyWitness implements AttendanceObligationPolicy
{
    public const VERSION = 'synthetic.schoolorg.obligation-policy.v1';

    /** @var list<string> */
    public array $verifiedExemptionLeaveIds = [];

    public bool $exemptClosedLeaves = true;

    public bool $requireCompleteSubgroupPartition = false;

    /** @var array<string, true> Map of "student_id:YYYY-MM-DD" => true for explicit policy exemptions */
    public array $exemptStudentDates = [];

    public function revision(ClassTermContext $context): string
    {
        return self::VERSION.':'.hash('sha256', json_encode([
            'scope' => $context->selection->ids(),
            'exempt_closed_leaves' => $this->exemptClosedLeaves,
            'require_complete_subgroup_partition' => $this->requireCompleteSubgroupPartition,
            'verified_leave_ids' => $this->verifiedExemptionLeaveIds,
            'exempt_student_dates' => array_keys($this->exemptStudentDates),
        ], JSON_THROW_ON_ERROR));
    }

    public function qualifySubgroupPartition(
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        array $activeStudentsByDate,
        array $heldSessions,
        bool $requireComplete = false,
    ): array {
        $groupsById = array_column($teaching->groups, null, 'id');
        $subjectsById = array_column($teaching->subjects, null, 'id');

        // Group parallel subgroups by (discipline_id, group.kind)
        $subgroupsBySplitKey = [];
        foreach ($teaching->subjects as $subject) {
            if ($subject['group_id'] === null) {
                continue;
            }
            $group = $groupsById[$subject['group_id']] ?? null;
            if ($group !== null && $group['class_id'] === $context->selection->classId) {
                $splitKey = $subject['discipline_id'].':'.$group['kind'];
                $subgroupsBySplitKey[$splitKey][$group['id']] = true;
            }
        }

        $gaps = [];
        foreach ($heldSessions as $session) {
            if ($session['group_id'] === null) {
                continue;
            }
            $subject = $subjectsById[$session['class_subject_id']] ?? null;
            $group = $groupsById[$session['group_id']] ?? null;
            if ($subject === null || $group === null) {
                continue;
            }
            if ($group['class_id'] === null) {
                $gaps[] = 'cross_class_group_applicability_unqualified';

                continue;
            }
            $splitKey = $subject['discipline_id'].':'.$group['kind'];
            $parallelGroupIds = array_keys($subgroupsBySplitKey[$splitKey] ?? [$group['id'] => true]);
            $date = $session['date'];

            foreach ($activeStudentsByDate[$date] ?? [] as $studentId) {
                if (isset($this->exemptStudentDates[$studentId.':'.$date])) {
                    continue;
                }
                $activeInParallel = 0;
                foreach ($memberships->intervals as $interval) {
                    if ($interval['student_id'] === $studentId
                        && in_array($interval['group_id'], $parallelGroupIds, true)
                        && $interval['joined_at'] <= $date
                        && ($interval['left_at'] === null || $date < $interval['left_at'])) {
                        $activeInParallel++;
                    }
                }
                if ($activeInParallel > 1) {
                    $gaps[] = 'subgroup_partition_ambiguous';
                } elseif ($this->requireCompleteSubgroupPartition && $activeInParallel === 0) {
                    $gaps[] = 'subgroup_partition_incomplete';
                }
            }
        }

        $gaps = array_values(array_unique($gaps));
        sort($gaps, SORT_STRING);
        if ($requireComplete && $gaps !== []) {
            throw new AttendanceObligationPolicyUnavailable($gaps[0]);
        }

        return $gaps;
    }

    public function evaluateOpportunity(
        ClassTermContext $context,
        array $session,
        string $studentId,
        array $studentLeaveIntervals,
        bool $requireComplete = false,
    ): string {
        if (($session['applicability'] ?? null) === 'unresolved_cross_class_group') {
            if ($requireComplete) {
                throw new AttendanceObligationPolicyUnavailable('cross_class_group_obligation_unresolved');
            }

            return 'unresolved_gap';
        }
        $date = (string) $session['date'];
        if (isset($this->exemptStudentDates[$studentId.':'.$date])) {
            return 'exempted';
        }
        if ($studentLeaveIntervals !== []) {
            foreach ($studentLeaveIntervals as $leave) {
                $verified = in_array($leave['id'], $this->verifiedExemptionLeaveIds, true)
                    || ($this->exemptClosedLeaves && $leave['ended_at'] !== null);
                if (! $verified) {
                    if ($requireComplete) {
                        throw new AttendanceObligationPolicyUnavailable('unverified_leave_exemption_gap');
                    }

                    return 'unresolved_gap';
                }
            }

            return 'exempted';
        }

        return 'obligatory';
    }
}
