<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use Carbon\CarbonImmutable;
use Contingent\Contracts\ClassRosterIntervalsReader;
use Contingent\Contracts\RosterIntervalsUnavailable;
use Contingent\Domain\Models\EnrollmentLeave;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Journal\Domain\Models\Attendance;
use LogicException;
use SchoolOrg\Contracts\AttendanceGroupMembershipReadAdmission;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceObligationPolicy;
use SchoolOrg\Contracts\AttendanceObligationPolicyUnavailable;
use SchoolOrg\Contracts\AttendanceOpportunitiesUnavailable;
use SchoolOrg\Contracts\AttendanceRosterReadAdmission;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunities;
use SchoolOrg\Contracts\ClassTermAttendanceOpportunitiesReader;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermGroupMembershipIntervalsReader;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;
use SchoolOrg\Contracts\ContingentAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\GroupMembershipIntervalsUnavailable;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SchoolOrgAttendanceSourceFrontierReader;
use SchoolOrg\Contracts\SessionInventoryUnavailable;

final readonly class ClassTermAttendanceOpportunitiesEloquentReader implements ClassTermAttendanceOpportunitiesReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private ClassTermGroupMembershipIntervalsReader $membershipsReader,
        private ClassRosterIntervalsReader $rosterReader,
        private ClassTermSessionInventoryReader $inventoryReader,
        private SchoolOrgAttendanceSourceFrontierReader $schoolOrgFrontierReader,
        private ContingentAttendanceSourceFrontierReader $contingentFrontierReader,
        private JournalAttendanceMaterializationClosureReader $closureReader,
        private AttendanceRosterReadAdmission $rosterAdmission,
        private AttendanceGroupMembershipReadAdmission $groupAdmission,
        private AttendanceSessionReadAdmission $sessionAdmission,
        private AttendanceObligationPolicy $obligationPolicy,
        private ReportingCapture $capture,
    ) {}

    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): ClassTermAttendanceOpportunities {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedRevision: $expectedRevision,
            parityRule: $parityRule,
            rowLimit: $rowLimit,
            requireComplete: false,
        );
    }

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): ClassTermAttendanceOpportunities {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedRevision: $expectedRevision,
            parityRule: $parityRule,
            rowLimit: $rowLimit,
            requireComplete: true,
        );
    }

    private function collect(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision,
        ?string $parityRule,
        int $rowLimit,
        bool $requireComplete,
    ): ClassTermAttendanceOpportunities {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded opportunities scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Attendance opportunities snapshot requires its own PostgreSQL transaction.');
        }
        $startsOn = $context->facts['term']['starts_on'];
        $endsOn = $context->facts['term']['ends_on'];

        try {
            $context = $this->contexts->read($context->selection, $context->revision);
            $this->assertAdmissions($actorId, $context);
            $schoolOrgFrontier = $requireComplete
                ? $this->schoolOrgFrontierReader->readQualified($context, $actorId, rowLimit: $rowLimit)
                : $this->schoolOrgFrontierReader->observe($context, $actorId, rowLimit: $rowLimit);
            $contingentFrontier = $requireComplete
                ? $this->contingentFrontierReader->readQualified($context, $actorId, rowLimit: $rowLimit)
                : $this->contingentFrontierReader->observe($context, $actorId, rowLimit: $rowLimit);
            $closure = $requireComplete
                ? $this->closureReader->readQualified($context, $actorId, parityRule: $parityRule, rowLimit: $rowLimit)
                : $this->closureReader->observe($context, $actorId, parityRule: $parityRule, rowLimit: $rowLimit);

            $memberships = $this->membershipsReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $schoolOrgFrontier->sourceRevision,
                expectedTeachingRevision: $closure->teachingRevision,
                rowLimit: $rowLimit,
            );
            $roster = $this->rosterReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $contingentFrontier->sourceRevision,
                rowLimit: $rowLimit,
            );
            $inventory = $this->inventoryReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $closure->sessionInventoryRevision,
                rowLimit: $rowLimit,
            );
            $cut = $this->capture->capture();

            $heldSessions = array_values(array_filter(
                $inventory->sessions,
                static fn (array $s): bool => $s['status'] === 'held',
            ));
            usort(
                $heldSessions,
                static fn (array $a, array $b): int => [$a['date'], $a['period_id'] ?? '', $a['id']] <=> [$b['date'], $b['period_id'] ?? '', $b['id']],
            );
            $heldSessionIds = array_column($heldSessions, 'id');
            $schoolEnrollmentIds = array_values(array_unique(array_column($roster->intervals, 'school_enrollment_id')));
            sort($schoolEnrollmentIds, SORT_STRING);

            [$attendanceRows, $leaves, $observed] = $db->transaction(
                function () use ($db, $context, $heldSessionIds, $schoolEnrollmentIds, $startsOn, $endsOn, $rowLimit): array {
                    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    $observed = $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                    $attendanceRows = [];
                    foreach (array_chunk($heldSessionIds, 200) as $batch) {
                        $query = Attendance::query()->useWritePdo()
                            ->where('school_id', $context->selection->schoolId)
                            ->whereIn('class_session_id', $batch)
                            ->select(['id', 'school_id', 'class_session_id', 'student_id', 'date', 'status', 'excuse_type', 'minutes_late', 'created_at', 'updated_at']);
                        foreach ($query->orderBy('id')->limit($rowLimit - count($attendanceRows) + 1)->get() as $row) {
                            $attrs = $row->getAttributes();
                            foreach ($attrs as $key => $value) {
                                $attrs[$key] = match (true) {
                                    $value === null => null,
                                    $key === 'minutes_late' => (int) $value,
                                    in_array($key, ['created_at', 'updated_at'], true) => $this->instant((string) $value),
                                    default => (string) $value,
                                };
                            }
                            $attendanceRows[$attrs['id']] = $attrs;
                        }
                        if (count($attendanceRows) > $rowLimit) {
                            throw new AttendanceOpportunitiesUnavailable('attendance_scan_limit');
                        }
                    }

                    $leaves = [];
                    foreach (array_chunk($schoolEnrollmentIds, 200) as $batch) {
                        $base = EnrollmentLeave::query()->useWritePdo()
                            ->where('school_id', $context->selection->schoolId)
                            ->whereIn('enrollment_id', $batch)
                            ->where('starts_at', '<=', $endsOn)
                            ->select(['id', 'enrollment_id', 'school_id', 'starts_at', 'planned_until', 'ended_at', 'reason', 'created_at', 'updated_at']);
                        foreach ([(clone $base)->whereNull('ended_at'), (clone $base)->where('ended_at', '>=', $startsOn)] as $branch) {
                            foreach ($branch->orderBy('id')->limit($rowLimit - count($leaves) + 1)->get() as $row) {
                                $attrs = $row->getAttributes();
                                foreach ($attrs as $key => $value) {
                                    $attrs[$key] = $value === null ? null : (in_array($key, ['created_at', 'updated_at'], true) ? $this->instant((string) $value) : (string) $value);
                                }
                                $leaves[$attrs['id']] = $attrs;
                            }
                            if (count($leaves) > $rowLimit) {
                                throw new AttendanceOpportunitiesUnavailable('leave_scan_limit');
                            }
                        }
                    }
                    ksort($attendanceRows, SORT_STRING);
                    ksort($leaves, SORT_STRING);

                    return [array_values($attendanceRows), array_values($leaves), $this->instant((string) $observed)];
                },
            );

            $this->contexts->read($context->selection, $context->revision);
            $afterCut = $this->capture->capture();
            if (! $cut->equals($afterCut)) {
                throw new AttendanceOpportunitiesUnavailable('attendance_opportunities_concurrent_change');
            }
        } catch (
            AttendanceSourceFrontierUnavailable
            |AttendanceMaterializationClosureUnavailable
            |AttendanceObligationPolicyUnavailable
            |GroupMembershipIntervalsUnavailable
            |RosterIntervalsUnavailable
            |SessionInventoryUnavailable $error
        ) {
            throw new AttendanceOpportunitiesUnavailable($error->getMessage());
        } catch (QueryException) {
            throw new AttendanceOpportunitiesUnavailable('attendance_opportunities_source_unavailable');
        }

        $activeStudentsByDate = [];
        $activeGroupMembersByDate = [];
        for ($cursor = CarbonImmutable::parse($startsOn); $cursor->toDateString() <= $endsOn; $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            $students = [];
            foreach ($roster->intervals as $interval) {
                if ($interval['from_inclusive'] <= $date && $date < $interval['until_exclusive']) {
                    $students[] = $interval['student_id'];
                }
            }
            $students = array_values(array_unique($students));
            sort($students, SORT_STRING);
            $activeStudentsByDate[$date] = $students;

            foreach ($memberships->intervals as $membership) {
                if ($membership['joined_at'] <= $date && ($membership['left_at'] === null || $date < $membership['left_at'])) {
                    $activeGroupMembersByDate[$membership['group_id']][$date][] = $membership['student_id'];
                }
            }
            foreach ($activeGroupMembersByDate as $groupId => $byDate) {
                if (isset($byDate[$date])) {
                    $unique = array_values(array_unique($byDate[$date]));
                    sort($unique, SORT_STRING);
                    $activeGroupMembersByDate[$groupId][$date] = $unique;
                }
            }
        }

        $leavesByStudent = [];
        $studentBySchoolEnrollment = [];
        foreach ($roster->intervals as $interval) {
            $studentBySchoolEnrollment[$interval['school_enrollment_id']] = $interval['student_id'];
        }
        foreach ($leaves as $leave) {
            $studentId = $studentBySchoolEnrollment[$leave['enrollment_id']] ?? null;
            if ($studentId !== null) {
                $leavesByStudent[$studentId][] = $leave;
            }
        }

        try {
            $policyRevision = $this->obligationPolicy->revision($context);
            $policyGaps = $this->obligationPolicy->qualifySubgroupPartition(
                context: $context,
                teaching: $memberships->teaching,
                memberships: $memberships,
                activeStudentsByDate: $activeStudentsByDate,
                heldSessions: $heldSessions,
                requireComplete: $requireComplete,
            );
        } catch (AttendanceObligationPolicyUnavailable $error) {
            throw new AttendanceOpportunitiesUnavailable($error->getMessage());
        }
        if ($requireComplete && $policyGaps !== []) {
            throw new AttendanceOpportunitiesUnavailable($policyGaps[0]);
        }

        $attendanceByPair = [];
        foreach ($attendanceRows as $row) {
            $pair = $row['class_session_id'].':'.$row['student_id'];
            if (isset($attendanceByPair[$pair])) {
                throw new AttendanceOpportunitiesUnavailable('duplicate_attendance_mark');
            }
            $attendanceByPair[$pair] = $row;
        }

        $counts = [
            'expected' => 0,
            'present' => 0,
            'late' => 0,
            'remote' => 0,
            'absent' => 0,
            'excused' => 0,
            'unmarked' => 0,
            'held_sessions' => $closure->heldSessions,
            'cancelled_sessions' => $closure->cancelledSessions,
            'unresolved_planned_sessions' => $closure->unresolvedPlannedSessions,
        ];
        $breakdown = [
            'present' => 0,
            'late' => 0,
            'remote' => 0,
            'absent_unexcused' => 0,
            'absent_excused' => 0,
            'absent_illness' => 0,
            'unmarked' => 0,
            'exempted' => 0,
        ];
        $opportunities = [];
        $eligiblePairs = [];

        foreach ($heldSessions as $session) {
            $date = $session['date'];
            $classStudents = $activeStudentsByDate[$date] ?? [];
            $candidates = $session['group_id'] === null
                ? $classStudents
                : array_values(array_intersect($classStudents, $activeGroupMembersByDate[$session['group_id']][$date] ?? []));
            sort($candidates, SORT_STRING);

            foreach ($candidates as $studentId) {
                $overlappingLeaves = [];
                foreach ($leavesByStudent[$studentId] ?? [] as $leave) {
                    if ($leave['starts_at'] <= $date && ($leave['ended_at'] === null || $date <= $leave['ended_at'])) {
                        $overlappingLeaves[] = $leave;
                    }
                }
                try {
                    $evaluation = $this->obligationPolicy->evaluateOpportunity(
                        context: $context,
                        session: $session,
                        studentId: $studentId,
                        studentLeaveIntervals: $overlappingLeaves,
                        requireComplete: $requireComplete,
                    );
                } catch (AttendanceObligationPolicyUnavailable $error) {
                    throw new AttendanceOpportunitiesUnavailable($error->getMessage());
                }

                $pair = $session['id'].':'.$studentId;
                if ($evaluation === 'exempted') {
                    if (isset($attendanceByPair[$pair])) {
                        throw new AttendanceOpportunitiesUnavailable('attendance_on_exempted_opportunity');
                    }
                    $breakdown['exempted']++;

                    continue;
                }
                if ($evaluation === 'unresolved_gap') {
                    $policyGaps[] = 'student_session_obligation_unresolved';
                    if ($requireComplete) {
                        throw new AttendanceOpportunitiesUnavailable('student_session_obligation_unresolved');
                    }
                }

                $eligiblePairs[$pair] = true;
                $counts['expected']++;
                $mark = $attendanceByPair[$pair] ?? null;
                if ($mark === null) {
                    $counts['unmarked']++;
                    $breakdown['unmarked']++;
                    $opportunities[] = [
                        'class_subject_id' => $session['class_subject_id'],
                        'date' => $date,
                        'excuse_type' => null,
                        'group_id' => $session['group_id'],
                        'session_id' => $session['id'],
                        'status' => 'unmarked',
                        'student_id' => $studentId,
                    ];

                    continue;
                }
                if ($mark['date'] !== $date || $mark['school_id'] !== $context->selection->schoolId) {
                    throw new AttendanceOpportunitiesUnavailable('attendance_date_or_scope_mismatch');
                }
                $status = $mark['status'];
                if (! in_array($status, ['present', 'late', 'remote', 'absent', 'excused'], true)) {
                    throw new AttendanceOpportunitiesUnavailable('attendance_status_invalid');
                }
                $counts[$status]++;
                match ($status) {
                    'present' => $breakdown['present']++,
                    'late' => $breakdown['late']++,
                    'remote' => $breakdown['remote']++,
                    'absent' => $breakdown['absent_unexcused']++,
                    'excused' => $mark['excuse_type'] === 'sick' ? $breakdown['absent_illness']++ : $breakdown['absent_excused']++,
                };
                $opportunities[] = [
                    'class_subject_id' => $session['class_subject_id'],
                    'date' => $date,
                    'excuse_type' => $mark['excuse_type'],
                    'group_id' => $session['group_id'],
                    'session_id' => $session['id'],
                    'status' => $status,
                    'student_id' => $studentId,
                ];
            }
        }

        foreach ($attendanceByPair as $pair => $row) {
            if (! isset($eligiblePairs[$pair])) {
                throw new AttendanceOpportunitiesUnavailable('attendance_outside_eligible_opportunity');
            }
        }

        $allGaps = array_values(array_unique([
            ...$schoolOrgFrontier->gaps,
            ...$contingentFrontier->gaps,
            ...$closure->gaps,
            ...$policyGaps,
        ]));
        sort($allGaps, SORT_STRING);

        $complete = $schoolOrgFrontier->isComplete()
            && $contingentFrontier->isComplete()
            && $closure->isClosed()
            && $allGaps === [];
        if ($requireComplete && ! $complete) {
            throw new AttendanceOpportunitiesUnavailable($allGaps[0] ?? 'attendance_opportunities_incomplete');
        }
        $validity = ($schoolOrgFrontier->validity === 'stale' || $contingentFrontier->validity === 'stale' || $closure->validity === 'stale')
            ? 'stale'
            : 'current';
        $checkpoint = $complete
            ? 'journal.opportunities.v1:'.$cut->epoch.':'.$cut->cursor.':'.substr($closure->checkpoint ?? '', -16)
            : null;
        $missingInput = $complete ? null : 'held_opportunities_attendance_and_closure_missing';

        $result = new ClassTermAttendanceOpportunities(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $closure->teachingRevision,
            membershipRevision: $memberships->revision,
            rosterRevision: $roster->revision,
            schoolOrgFrontierRevision: $schoolOrgFrontier->revision,
            contingentFrontierRevision: $contingentFrontier->revision,
            materializationClosureRevision: $closure->revision,
            sessionInventoryRevision: $inventory->revision,
            policyRevision: $policyRevision,
            captureCut: $cut,
            startsOn: $startsOn,
            endsOn: $endsOn,
            counts: $counts,
            statusBreakdown: $breakdown,
            opportunities: $opportunities,
            completeness: $complete ? 'complete' : 'partial',
            validity: $validity,
            checkpoint: $checkpoint,
            missingInput: $missingInput,
            gaps: $allGaps,
            observedAt: $observed,
            fetchedAt: $this->instant('now'),
        );
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $result->revision)) {
            throw new AttendanceOpportunitiesUnavailable('attendance_opportunities_changed');
        }
        $this->assertAdmissions($actorId, $context);

        return $result;
    }

    private function assertAdmissions(string $actorId, ClassTermContext $context): void
    {
        $this->rosterAdmission->assertCurrent($actorId, $context);
        $this->groupAdmission->assertCurrent($actorId, $context);
        $this->sessionAdmission->assertCurrent($actorId, $context);
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
