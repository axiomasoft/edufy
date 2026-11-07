<?php

declare(strict_types=1);

namespace SchoolOrg\Contracts;

/**
 * External policy port for approved_obligation_and_exemption_policy (I02 M7).
 * Default production binding is UnavailableAttendanceObligationPolicy, which fails closed.
 */
interface AttendanceObligationPolicy
{
    public function revision(ClassTermContext $context): string;

    /**
     * Evaluate whether the subgroup membership partition for active class students on each session date is unambiguous and complete.
     *
     * @param  array<string, list<string>>  $activeStudentsByDate  Map of YYYY-MM-DD => list of active student UUIDs in the class.
     * @param  list<array<string, mixed>>  $heldSessions  Held sessions in [starts_on, ends_on].
     * @return list<string> Explicit gap codes if any date/subgroup partition is ambiguous or incomplete.
     */
    public function qualifySubgroupPartition(
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        ClassTermGroupMembershipIntervals $memberships,
        array $activeStudentsByDate,
        array $heldSessions,
        bool $requireComplete = false,
    ): array;

    /**
     * Evaluate whether a candidate student on a held session has an obligatory attendance opportunity, is exempted, or has an unresolved policy gap.
     *
     * @param  array<string, mixed>  $session
     * @param  list<array<string, mixed>>  $studentLeaveIntervals  Overlapping leave intervals for this student on session['date'].
     * @return 'obligatory'|'exempted'|'unresolved_gap'
     */
    public function evaluateOpportunity(
        ClassTermContext $context,
        array $session,
        string $studentId,
        array $studentLeaveIntervals,
        bool $requireComplete = false,
    ): string;
}
