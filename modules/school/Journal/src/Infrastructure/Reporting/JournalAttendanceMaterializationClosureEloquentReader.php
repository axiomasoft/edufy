<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Journal\Domain\Models\Attendance;
use LogicException;
use SchoolOrg\Contracts\AttendanceMaterializationClosure;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\AttendanceSourceFrontierContract;
use SchoolOrg\Contracts\AttendanceSourceFrontierUnavailable;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermSessionInventoryReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\JournalAttendanceMaterializationClosureReader;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\SessionInventoryUnavailable;
use SchoolOrg\Contracts\TimetableAttendanceMaterializationReader;

final readonly class JournalAttendanceMaterializationClosureEloquentReader implements JournalAttendanceMaterializationClosureReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private ClassTermTeachingReader $teachings,
        private TimetableAttendanceMaterializationReader $timetableReader,
        private ClassTermSessionInventoryReader $inventoryReader,
        private AttendanceSessionReadAdmission $admission,
        private ReportingCapture $capture,
        private AttendanceSourceFrontierContract $frontierContract,
    ) {}

    public function observe(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedClosureRevision = null,
        ?string $expectedSessionRevision = null,
        ?string $expectedScheduleRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): AttendanceMaterializationClosure {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedClosureRevision: $expectedClosureRevision,
            expectedSessionRevision: $expectedSessionRevision,
            expectedScheduleRevision: $expectedScheduleRevision,
            parityRule: $parityRule,
            rowLimit: $rowLimit,
            requireComplete: false,
        );
    }

    public function readQualified(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedClosureRevision = null,
        ?string $expectedSessionRevision = null,
        ?string $expectedScheduleRevision = null,
        ?string $parityRule = null,
        int $rowLimit = 10000,
    ): AttendanceMaterializationClosure {
        return $this->collect(
            context: $context,
            actorId: $actorId,
            expectedClosureRevision: $expectedClosureRevision,
            expectedSessionRevision: $expectedSessionRevision,
            expectedScheduleRevision: $expectedScheduleRevision,
            parityRule: $parityRule,
            rowLimit: $rowLimit,
            requireComplete: true,
        );
    }

    private function collect(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedClosureRevision,
        ?string $expectedSessionRevision,
        ?string $expectedScheduleRevision,
        ?string $parityRule,
        int $rowLimit,
        bool $requireComplete,
    ): AttendanceMaterializationClosure {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded materialization closure scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Materialization closure requires its own PostgreSQL transaction.');
        }
        try {
            $context = $this->contexts->read($context->selection, $context->revision);
            $this->admission->assertCurrent($actorId, $context);
            $teaching = $this->teachings->read($context, $actorId, rowLimit: $rowLimit);
            $timetable = $this->timetableReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $expectedScheduleRevision,
                expectedTeachingRevision: $teaching->revision,
                parityRule: $parityRule,
                rowLimit: $rowLimit,
            );
            $inventory = $this->inventoryReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $expectedSessionRevision,
                rowLimit: $rowLimit,
            );
            $cut = $this->capture->capture();

            $nonHeldSessionIds = [];
            foreach ([...$inventory->sessions, ...$inventory->unresolvedSessions] as $session) {
                if ($session['status'] !== 'held') {
                    $nonHeldSessionIds[] = $session['id'];
                }
            }
            sort($nonHeldSessionIds, SORT_STRING);

            $attendanceOnNonHeld = $db->transaction(function () use ($db, $context, $nonHeldSessionIds): int {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $count = 0;
                foreach (array_chunk($nonHeldSessionIds, 200) as $batch) {
                    $count += Attendance::query()->useWritePdo()
                        ->where('school_id', $context->selection->schoolId)
                        ->whereIn('class_session_id', $batch)
                        ->count();
                }

                return $count;
            });

            $afterTimetable = $this->timetableReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $timetable->revision,
                expectedTeachingRevision: $teaching->revision,
                parityRule: $timetable->parityRule,
                rowLimit: $rowLimit,
            );
            $afterInventory = $this->inventoryReader->read(
                context: $context,
                actorId: $actorId,
                expectedRevision: $inventory->revision,
                rowLimit: $rowLimit,
            );
            $afterCut = $this->capture->capture();
            if (! $cut->equals($afterCut) || $afterTimetable->revision !== $timetable->revision || $afterInventory->revision !== $inventory->revision) {
                throw new AttendanceMaterializationClosureUnavailable('materialization_closure_concurrent_change');
            }
        } catch (SessionInventoryUnavailable|AttendanceSourceFrontierUnavailable $error) {
            throw new AttendanceMaterializationClosureUnavailable($error->getMessage());
        } catch (QueryException) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_closure_source_unavailable');
        }

        if ($attendanceOnNonHeld > 0) {
            throw new AttendanceMaterializationClosureUnavailable('attendance_on_non_held_session');
        }

        $sessionsBySlot = [];
        $heldSessions = 0;
        $cancelledSessions = 0;
        $unresolvedPlannedSessions = 0;
        foreach ($inventory->sessions as $session) {
            $slotKey = $session['class_subject_id'].':'.$session['date'].':'.($session['period_id'] ?? '');
            $sessionsBySlot[$slotKey] = $session;
            if ($session['status'] === 'held') {
                $heldSessions++;
            } elseif ($session['status'] === 'cancelled') {
                $cancelledSessions++;
            } else {
                $unresolvedPlannedSessions++;
            }
        }

        $expectedSlotsByKey = [];
        $unmaterializedSlots = [];
        $staleSessions = [];
        foreach ($timetable->slots as $slot) {
            $key = $slot->slotKey();
            $expectedSlotsByKey[$key] = $slot;
            $session = $sessionsBySlot[$key] ?? null;
            if ($session === null) {
                $unmaterializedSlots[] = $slot->toArray();

                continue;
            }
            if ($slot->status === 'cancelled' && $session['status'] !== 'cancelled') {
                $staleSessions[] = [
                    'id' => $session['id'],
                    'reason' => 'timetable_cancelled_slot_not_cancelled',
                    'slot_key' => $key,
                ];
            } elseif ($session['delivery_mode'] !== $slot->deliveryMode) {
                $staleSessions[] = [
                    'id' => $session['id'],
                    'reason' => 'delivery_mode_mismatch',
                    'slot_key' => $key,
                ];
            }
        }

        $hasTimetableSchedule = ($timetable->dependencies['entries'] ?? []) !== [] || ($timetable->dependencies['changes'] ?? []) !== [];
        if ($hasTimetableSchedule) {
            foreach ($sessionsBySlot as $key => $session) {
                if (! isset($expectedSlotsByKey[$key]) && ($session['status'] === 'planned' || $session['timetable_entry_id'] !== null)) {
                    $staleSessions[] = [
                        'id' => $session['id'],
                        'reason' => 'stale_moved_or_removed_session',
                        'slot_key' => $key,
                    ];
                }
            }
        }

        $unresolvedCrossClassSessions = count($inventory->unresolvedSessions) + count($timetable->unresolvedCrossClassSlots);
        $closureGaps = [...$timetable->gaps];
        if ($unmaterializedSlots !== []) {
            $closureGaps[] = 'timetable_slot_unmaterialized';
        }
        if ($staleSessions !== []) {
            $closureGaps[] = 'timetable_journal_materialization_drift';
        }
        if ($unresolvedPlannedSessions > 0) {
            $closureGaps[] = 'unresolved_planned_sessions_present';
        }
        if ($unresolvedCrossClassSessions > 0) {
            $closureGaps[] = 'cross_class_group_applicability_unqualified';
        }
        $closureGaps = array_values(array_unique($closureGaps));
        sort($closureGaps, SORT_STRING);

        $evidence = [
            'cancelled_sessions' => $cancelledSessions,
            'closure_gaps' => $closureGaps,
            'context_revision' => $context->revision,
            'held_sessions' => $heldSessions,
            'schedule_revision' => $timetable->revision,
            'session_inventory_revision' => $inventory->revision,
            'stale_session_count' => count($staleSessions),
            'teaching_revision' => $teaching->revision,
            'unmaterialized_slot_count' => count($unmaterializedSlots),
            'unresolved_cross_class_sessions' => $unresolvedCrossClassSessions,
            'unresolved_planned_sessions' => $unresolvedPlannedSessions,
        ];

        try {
            $decision = $this->frontierContract->qualifyMaterializationClosure(
                actorId: $actorId,
                context: $context,
                teaching: $teaching,
                timetable: $timetable,
                inventory: $inventory,
                captureCut: $cut,
                evidence: $evidence,
                requireComplete: $requireComplete,
            );
        } catch (AttendanceSourceFrontierUnavailable $error) {
            throw new AttendanceMaterializationClosureUnavailable($error->getMessage());
        }
        if ($requireComplete && ($decision->completeness !== 'complete' || $decision->validity !== 'current')) {
            throw new AttendanceMaterializationClosureUnavailable($decision->gaps[0] ?? $decision->missingInput ?? 'materialization_closure_incomplete');
        }

        $observedAt = $timetable->observedAt <= $inventory->observedAt ? $timetable->observedAt : $inventory->observedAt;
        $closure = new AttendanceMaterializationClosure(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $teaching->revision,
            scheduleRevision: $timetable->revision,
            sessionInventoryRevision: $inventory->revision,
            startsOn: $context->facts['term']['starts_on'],
            endsOn: $context->facts['term']['ends_on'],
            captureCut: $cut,
            heldSessions: $heldSessions,
            cancelledSessions: $cancelledSessions,
            unresolvedPlannedSessions: $unresolvedPlannedSessions,
            unresolvedCrossClassSessions: $unresolvedCrossClassSessions,
            unmaterializedSlots: $unmaterializedSlots,
            staleSessions: $staleSessions,
            completeness: $decision->completeness,
            validity: $decision->validity,
            checkpoint: $decision->checkpoint,
            missingInput: $decision->missingInput,
            gaps: $decision->gaps,
            observedAt: $observedAt,
            fetchedAt: $this->instant('now'),
        );
        if ($expectedClosureRevision !== null && ! hash_equals($expectedClosureRevision, $closure->revision)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_closure_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $closure;
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
