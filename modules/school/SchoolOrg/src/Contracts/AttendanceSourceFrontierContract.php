<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * External policy/baseline port for verified_historical_baseline and approved_source_frontier_contract (I02 M1-M6).
 * Default production binding is UnavailableAttendanceSourceFrontierContract, which fails closed on qualification
 * and never promotes current snapshots to historical baselines.
 */
interface AttendanceSourceFrontierContract
{
    /**
     * @param  array<string, mixed>  $evidence
     */
    public function qualifySchoolOrg(
        string $actorId,
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision;

    /**
     * @param  list<array<string, mixed>>  $rosterIntervals
     * @param  list<array<string, mixed>>  $leaveIntervals
     * @param  array<string, mixed>  $evidence
     */
    public function qualifyContingent(
        string $actorId,
        ClassTermContext $context,
        array $rosterIntervals,
        array $leaveIntervals,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision;

    /**
     * @param  array<string, mixed>  $evidence
     */
    public function qualifyMaterializationClosure(
        string $actorId,
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        TimetableMaterializationManifest $timetable,
        ClassTermSessionInventory $inventory,
        ReportingCaptureCut $captureCut,
        array $evidence,
        bool $requireComplete = false,
    ): AttendanceSourceFrontierDecision;
}
