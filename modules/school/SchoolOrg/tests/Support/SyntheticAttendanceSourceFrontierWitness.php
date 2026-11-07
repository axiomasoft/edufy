<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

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
 * Explicit synthetic test witness for verified_historical_baseline and approved_source_frontier_contract (I02 M1-M6).
 * Not a production authority or baseline witness.
 */
final class SyntheticAttendanceSourceFrontierWitness implements AttendanceSourceFrontierContract
{
    public ?ReportingCaptureCut $attestedCut = null;

    public ?string $expectedContextRevision = null;

    public ?string $expectedTeachingRevision = null;

    public ?string $expectedMembershipRevision = null;

    public ?string $expectedRosterRevision = null;

    public ?string $expectedLeavesDigest = null;

    public ?string $expectedScheduleRevision = null;

    public ?string $expectedSessionInventoryRevision = null;

    /** @var list<string> */
    public array $attestedDefaultedJoinMemberIds = [];

    /** @var list<string> */
    public array $attestedOpenLeaveIds = [];

    public bool $allowAllDefaultedJoinDates = false;

    public static function forCut(ReportingCaptureCut $cut, ?ClassTermContext $context = null): self
    {
        $witness = new self;
        $witness->attestedCut = $cut;
        $witness->expectedContextRevision = $context?->revision;

        return $witness;
    }

    public function qualifySchoolOrg(
        string $actorId,
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision {
        $gaps = [];
        $validity = 'current';
        if ($this->attestedCut !== null && ! $this->attestedCut->equals($captureCut)) {
            $gaps[] = 'schoolorg_frontier_capture_cut_drift';
            $validity = 'stale';
        }
        if ($this->expectedContextRevision !== null && $this->expectedContextRevision !== $context->revision) {
            $gaps[] = 'schoolorg_frontier_context_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedTeachingRevision !== null && $this->expectedTeachingRevision !== $teaching->revision) {
            $gaps[] = 'schoolorg_frontier_teaching_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedMembershipRevision !== null && $this->expectedMembershipRevision !== $memberships->revision) {
            $gaps[] = 'schoolorg_frontier_membership_revision_drift';
            $validity = 'stale';
        }
        if (! $this->allowAllDefaultedJoinDates) {
            $unattested = array_diff($evidence['defaulted_join_date_candidate_ids'] ?? [], $this->attestedDefaultedJoinMemberIds);
            if ($unattested !== []) {
                $gaps[] = 'group_membership_defaulted_join_date_unverified';
            }
        }
        if (($evidence['unresolved_cross_class_group_ids'] ?? []) !== []) {
            $gaps[] = 'cross_class_groups_are_candidates_not_class_eligibility';
        }
        if ($gaps !== []) {
            if ($requireComplete) {
                throw new AttendanceSourceFrontierUnavailable($gaps[0]);
            }

            return AttendanceSourceFrontierDecision::partial(
                missingInput: 'historical_group_teaching_calendar_and_session_closure_missing',
                gaps: $gaps,
                validity: $validity,
            );
        }

        $checkpoint = 'synthetic.schoolorg.frontier.v1:'.$captureCut->epoch.':'.$captureCut->cursor.':'.substr($memberships->revision, -16);

        return AttendanceSourceFrontierDecision::complete($checkpoint);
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
        $gaps = [];
        $validity = 'current';
        if ($this->attestedCut !== null && ! $this->attestedCut->equals($captureCut)) {
            $gaps[] = 'contingent_frontier_capture_cut_drift';
            $validity = 'stale';
        }
        if ($this->expectedContextRevision !== null && $this->expectedContextRevision !== $context->revision) {
            $gaps[] = 'contingent_frontier_context_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedRosterRevision !== null && $this->expectedRosterRevision !== ($evidence['roster_revision'] ?? null)) {
            $gaps[] = 'contingent_frontier_roster_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedLeavesDigest !== null && $this->expectedLeavesDigest !== ($evidence['leaves_digest'] ?? null)) {
            $gaps[] = 'contingent_frontier_leave_revision_drift';
            $validity = 'stale';
        }
        $unattestedOpenLeaves = array_diff($evidence['open_leave_ids'] ?? [], $this->attestedOpenLeaveIds);
        if ($unattestedOpenLeaves !== []) {
            $gaps[] = 'open_ended_leave_in_reporting_term';
        }
        if ($gaps !== []) {
            if ($requireComplete) {
                throw new AttendanceSourceFrontierUnavailable($gaps[0]);
            }

            return AttendanceSourceFrontierDecision::partial(
                missingInput: 'historical_roster_baseline_and_frontier_missing',
                gaps: $gaps,
                validity: $validity,
            );
        }

        $checkpoint = 'synthetic.contingent.frontier.v1:'.$captureCut->epoch.':'.$captureCut->cursor.':'.substr((string) ($evidence['roster_revision'] ?? ''), -16);

        return AttendanceSourceFrontierDecision::complete($checkpoint);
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
        $gaps = [...($evidence['closure_gaps'] ?? [])];
        $validity = 'current';
        if ($this->attestedCut !== null && ! $this->attestedCut->equals($captureCut)) {
            $gaps[] = 'materialization_closure_capture_cut_drift';
            $validity = 'stale';
        }
        if ($this->expectedContextRevision !== null && $this->expectedContextRevision !== $context->revision) {
            $gaps[] = 'materialization_closure_context_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedTeachingRevision !== null && $this->expectedTeachingRevision !== $teaching->revision) {
            $gaps[] = 'materialization_closure_teaching_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedScheduleRevision !== null && $this->expectedScheduleRevision !== $timetable->revision) {
            $gaps[] = 'materialization_closure_schedule_revision_drift';
            $validity = 'stale';
        }
        if ($this->expectedSessionInventoryRevision !== null && $this->expectedSessionInventoryRevision !== $inventory->revision) {
            $gaps[] = 'materialization_closure_session_revision_drift';
            $validity = 'stale';
        }
        $gaps = array_values(array_unique($gaps));
        if ($gaps !== []) {
            if ($requireComplete) {
                throw new AttendanceSourceFrontierUnavailable($gaps[0]);
            }

            return AttendanceSourceFrontierDecision::partial(
                missingInput: 'historical_calendar_and_session_inventory_closure_missing',
                gaps: $gaps,
                validity: $validity,
            );
        }

        $checkpoint = 'synthetic.materialization.closure.v1:'.$captureCut->epoch.':'.$captureCut->cursor.':'.substr($inventory->revision, -16);

        return AttendanceSourceFrontierDecision::complete($checkpoint);
    }
}
