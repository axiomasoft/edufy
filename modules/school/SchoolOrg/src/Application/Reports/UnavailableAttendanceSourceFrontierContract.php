<?php

declare(strict_types=1);

namespace SchoolOrg\Application\Reports;

use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierDecision;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervals;
use SchoolOrg\Contracts\ClassTermSessionInventory;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\TimetableMaterializationManifest;

/**
 * Default fail-closed production adapter for verified_historical_baseline and approved_source_frontier_contract.
 * Never fabricates a historical baseline from a current snapshot.
 */
final class UnavailableAttendanceSourceFrontierContract implements AttendanceSourceFrontierContract
{
    public function qualifySchoolOrg(
        string $actorId,
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision {
        if ($requireComplete) {
            throw new AttendanceSourceFrontierUnavailable('verified_historical_baseline_and_source_frontier_contract_unavailable');
        }
        $gaps = [
            'historical_calendar_baseline_and_change_frontier_missing',
            'group_membership_opening_baseline_and_change_frontier_missing',
            'historical_teaching_and_group_applicability_missing',
        ];
        if (($evidence['defaulted_join_date_candidate_ids'] ?? []) !== []) {
            $gaps[] = 'group_membership_defaulted_join_date_unverified';
        }
        if (($evidence['unresolved_cross_class_group_ids'] ?? []) !== []) {
            $gaps[] = 'cross_class_groups_are_candidates_not_class_eligibility';
        }

        return AttendanceSourceFrontierDecision::partial(
            missingInput: 'historical_group_teaching_calendar_and_session_closure_missing',
            gaps: $gaps,
        );
    }

    public function qualifyContingent(
        string $actorId,
        ClassTermContext $context,
        array $rosterIntervals,
        array $leaveIntervals,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision {
        if ($requireComplete) {
            throw new AttendanceSourceFrontierUnavailable('verified_historical_baseline_and_source_frontier_contract_unavailable');
        }
        $gaps = [
            'verified_opening_baseline_missing',
            'authoritative_change_frontier_missing',
        ];
        foreach ($evidence['invariant_gaps'] ?? [] as $gap) {
            if (is_string($gap) && $gap !== '') {
                $gaps[] = $gap;
            }
        }

        return AttendanceSourceFrontierDecision::partial(
            missingInput: 'historical_roster_baseline_and_frontier_missing',
            gaps: $gaps,
        );
    }

    public function qualifyMaterializationClosure(
        string $actorId,
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        TimetableMaterializationManifest $timetable,
        ClassTermSessionInventory $inventory,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision {
        if ($requireComplete) {
            throw new AttendanceSourceFrontierUnavailable('verified_historical_baseline_and_source_frontier_contract_unavailable');
        }
        $gaps = [
            'timetable_materialization_and_journal_closure_missing',
            'historical_session_materialization_baseline_and_change_frontier_missing',
            'journal_session_universe_and_attendance_closure_missing',
            ...$timetable->gaps,
        ];
        foreach ($evidence['closure_gaps'] ?? [] as $gap) {
            if (is_string($gap) && $gap !== '') {
                $gaps[] = $gap;
            }
        }

        return AttendanceSourceFrontierDecision::partial(
            missingInput: 'historical_calendar_and_session_inventory_closure_missing',
            gaps: $gaps,
        );
    }
}
