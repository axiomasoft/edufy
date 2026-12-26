<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use SchoolOrg\Contracts\AttendanceMaterializationClosureUnavailable;
use SchoolOrg\Contracts\AttendanceSessionReadAdmission;
use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermContextReader;
use SchoolOrg\Contracts\ClassTermTeachingReader;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;
use SchoolOrg\Contracts\ContextSnapshotUnavailableException;
use SchoolOrg\Contracts\ReportingCapture;
use SchoolOrg\Contracts\ReportingCaptureCut;
use SchoolOrg\Contracts\ScheduleAudience;
use SchoolOrg\Contracts\ScheduleCalendarDay;
use SchoolOrg\Contracts\SessionInventoryUnavailable;
use SchoolOrg\Contracts\TimetableAttendanceMaterializationReader;
use SchoolOrg\Contracts\TimetableMaterializationManifest;
use SchoolOrg\Contracts\TimetableMaterializationSlot;
use Throwable;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

final readonly class TimetableAttendanceMaterializationEloquentReader implements TimetableAttendanceMaterializationReader
{
    public function __construct(
        private TenantContext $tenant,
        private ClassTermContextReader $contexts,
        private ClassTermTeachingReader $teachings,
        private AttendanceSessionReadAdmission $admission,
        private ReportingCapture $capture,
        private CalendarPolicy $calendarPolicy,
        private SettingsPort $settings,
    ) {}

    public function read(
        ClassTermContext $context,
        string $actorId,
        ?string $expectedRevision = null,
        ?string $expectedTeachingRevision = null,
        ?string $parityRule = null,
        ?string $windowFrom = null,
        ?string $windowTo = null,
        int $rowLimit = 10000,
    ): TimetableMaterializationManifest {
        $this->tenant->assertKey(new TenantKey('school', $context->selection->schoolId));
        if ($rowLimit < 1 || $rowLimit > 10000 || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $actorId) !== 1) {
            throw new InvalidArgumentException('Canonical actor and bounded Timetable materialization scan required.');
        }
        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Timetable materialization manifest requires its own PostgreSQL transaction.');
        }
        $startsOn = $context->facts['term']['starts_on'];
        $endsOn = $context->facts['term']['ends_on'];
        if (($windowFrom !== null && $windowFrom !== $startsOn) || ($windowTo !== null && $windowTo !== $endsOn)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_window_clamped_or_inexact');
        }
        if ((new DateTimeImmutable($startsOn))->diff(new DateTimeImmutable($endsOn))->days >= 366) {
            throw new InvalidArgumentException('Materialization interval must be at most 366 local dates.');
        }
        $resolvedParity = $parityRule ?? $this->resolveParityRule($context->selection->schoolId);
        if (! in_array($resolvedParity, ['iso_calendar_week', 'term_relative'], true)) {
            throw new AttendanceMaterializationClosureUnavailable('materialization_parity_rule_invalid');
        }

        try {
            $context = $this->contexts->read($context->selection, $context->revision);
            $this->admission->assertCurrent($actorId, $context);
            $teaching = $this->teachings->read($context, $actorId, $expectedTeachingRevision, $rowLimit);
            $cut = $this->capture->capture();
            $subjectIds = array_keys($teaching->audiences());
            sort($subjectIds, SORT_STRING);

            [$entries, $changes, $externalCalendarDays, $observed] = $db->transaction(
                function () use ($db, $context, $subjectIds, $startsOn, $endsOn, $rowLimit): array {
                    $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                    $observed = $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                    $entries = [];
                    foreach (array_chunk($subjectIds, 200) as $batch) {
                        $base = TimetableEntry::query()->useWritePdo()
                            ->where('school_id', $context->selection->schoolId)
                            ->whereIn('class_subject_id', $batch)
                            ->select(['id', 'school_id', 'class_id', 'group_id', 'class_subject_id', 'period_id',
                                'teacher_id', 'room_id', 'weekday', 'week_parity', 'valid_from', 'valid_to', 'created_at', 'updated_at']);
                        $this->collectEntries($base, $entries, $rowLimit);
                    }
                    $entryIds = array_keys($entries);
                    sort($entryIds, SORT_STRING);

                    $changes = [];
                    foreach (array_chunk($entryIds, 200) as $batch) {
                        $byEntry = LessonChange::query()->useWritePdo()
                            ->where('school_id', $context->selection->schoolId)
                            ->whereIn('timetable_entry_id', $batch)
                            ->select(['id', 'school_id', 'timetable_entry_id', 'date', 'change_type',
                                'substitute_teacher_id', 'room_id', 'moved_to_date', 'period_id', 'class_subject_id', 'created_at', 'updated_at']);
                        $this->collectChanges((clone $byEntry)->where('date', '>=', $startsOn)->where('date', '<=', $endsOn), $changes, $rowLimit);
                        $this->collectChanges((clone $byEntry)->where('moved_to_date', '>=', $startsOn)->where('moved_to_date', '<=', $endsOn), $changes, $rowLimit);
                    }
                    foreach (array_chunk($subjectIds, 200) as $batch) {
                        $bySubject = LessonChange::query()->useWritePdo()
                            ->where('school_id', $context->selection->schoolId)
                            ->whereIn('class_subject_id', $batch)
                            ->select(['id', 'school_id', 'timetable_entry_id', 'date', 'change_type',
                                'substitute_teacher_id', 'room_id', 'moved_to_date', 'period_id', 'class_subject_id', 'created_at', 'updated_at']);
                        $this->collectChanges((clone $bySubject)->where('date', '>=', $startsOn)->where('date', '<=', $endsOn), $changes, $rowLimit);
                        $this->collectChanges((clone $bySubject)->where('moved_to_date', '>=', $startsOn)->where('moved_to_date', '<=', $endsOn), $changes, $rowLimit);
                    }

                    // For incoming moves originating from outside [starts_on, ends_on], also load all source-date changes on that entry.
                    $externalSourceDates = [];
                    $incomingEntryIds = [];
                    foreach ($changes as $change) {
                        if ($change['change_type'] === 'moved' && $change['moved_to_date'] !== null
                            && $change['moved_to_date'] >= $startsOn && $change['moved_to_date'] <= $endsOn
                            && ($change['date'] < $startsOn || $change['date'] > $endsOn)) {
                            $externalSourceDates[$change['date']] = true;
                            if ($change['timetable_entry_id'] !== null) {
                                $incomingEntryIds[$change['timetable_entry_id']] = true;
                            }
                        }
                    }
                    if ($externalSourceDates !== [] && $incomingEntryIds !== []) {
                        $sourceDates = array_keys($externalSourceDates);
                        sort($sourceDates, SORT_STRING);
                        foreach (array_chunk(array_keys($incomingEntryIds), 200) as $batch) {
                            $sourceQuery = LessonChange::query()->useWritePdo()
                                ->where('school_id', $context->selection->schoolId)
                                ->whereIn('timetable_entry_id', $batch)
                                ->whereIn('date', $sourceDates)
                                ->select(['id', 'school_id', 'timetable_entry_id', 'date', 'change_type',
                                    'substitute_teacher_id', 'room_id', 'moved_to_date', 'period_id', 'class_subject_id', 'created_at', 'updated_at']);
                            $this->collectChanges($sourceQuery, $changes, $rowLimit);
                        }
                    }

                    ksort($entries, SORT_STRING);
                    ksort($changes, SORT_STRING);

                    return [array_values($entries), array_values($changes), [], $this->instant((string) $observed)];
                },
            );

            $afterTeaching = $this->teachings->read($context, $actorId, $teaching->revision, $rowLimit);
            $this->contexts->read($context->selection, $context->revision);
            $afterCut = $this->capture->capture();
            if (! $cut->equals($afterCut) || $afterTeaching->revision !== $teaching->revision) {
                throw new AttendanceMaterializationClosureUnavailable('timetable_materialization_concurrent_change');
            }
        } catch (ContextSnapshotUnavailableException|SessionInventoryUnavailable $error) {
            throw new AttendanceMaterializationClosureUnavailable($error->getMessage());
        } catch (QueryException) {
            throw new AttendanceMaterializationClosureUnavailable('timetable_materialization_source_unavailable');
        }

        $manifest = $this->buildManifest(
            context: $context,
            teaching: $teaching,
            parityRule: $resolvedParity,
            startsOn: $startsOn,
            endsOn: $endsOn,
            entries: $entries,
            changes: $changes,
            externalCalendarDays: $externalCalendarDays,
            captureCut: $cut,
            observedAt: $observed,
            fetchedAt: $this->instant('now'),
        );
        if ($expectedRevision !== null && ! hash_equals($expectedRevision, $manifest->revision)) {
            throw new AttendanceMaterializationClosureUnavailable('timetable_materialization_changed');
        }
        $this->admission->assertCurrent($actorId, $context);

        return $manifest;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  list<array<string, mixed>>  $changes
     * @param  array<string, list<ScheduleCalendarDay>>  $externalCalendarDays
     */
    private function buildManifest(
        ClassTermContext $context,
        ClassTermTeachingSnapshot $teaching,
        string $parityRule,
        string $startsOn,
        string $endsOn,
        array $entries,
        array $changes,
        array $externalCalendarDays,
        ReportingCaptureCut $captureCut,
        string $observedAt,
        string $fetchedAt,
    ): TimetableMaterializationManifest {
        $audiences = $teaching->audiences();
        $groupsById = array_column($teaching->groups, null, 'id');
        $scheduleAudiences = [];
        $applicabilities = [];
        $classActive = (bool) $context->facts['class']['is_active'];
        $classGrade = (int) $context->facts['class']['grade'];

        foreach ($audiences as $subjectId => $subject) {
            $group = $subject['group_id'] === null ? null : ($groupsById[$subject['group_id']] ?? null);
            $applicability = (string) $subject['applicability'];
            $applicabilities[$subjectId] = $applicability;
            $isCross = $applicability === 'unresolved_cross_class_group';
            $groupActive = $group === null ? true : (bool) $group['is_active'];
            $scheduleAudiences[$subjectId] = new ScheduleAudience(
                subjectId: $subjectId,
                classId: $subject['class_id'],
                groupId: $subject['group_id'],
                teacherId: $subject['teacher_id'] ?? null,
                academicYearId: $context->selection->academicYearId,
                grade: $isCross ? null : $classGrade,
                active: ($isCross ? true : $classActive) && $groupActive,
                calendarClassId: $isCross ? null : $context->selection->classId,
            );
        }

        $calendarDaysByDate = $externalCalendarDays;
        foreach ($context->facts['calendar'] ?? $context->facts['calendar_days'] ?? [] as $day) {
            $calendarDaysByDate[$day['date']][] = new ScheduleCalendarDay(
                type: (string) $day['day_type'],
                weekday: $day['moved_from_weekday'] === null ? null : (int) $day['moved_from_weekday'],
                grade: $day['grade'] === null ? null : (int) $day['grade'],
                classId: $day['class_id'],
            );
        }

        $entriesById = array_column($entries, null, 'id');
        $changesByDate = [];
        $incomingByTargetDate = [];
        $changesByEntryAndDate = [];
        $outgoingMoves = [];
        $incomingMoves = [];

        foreach ($changes as $change) {
            if ($change['change_type'] === 'moved' && $change['moved_to_date'] === null) {
                throw new AttendanceMaterializationClosureUnavailable('move_target_date_missing');
            }
            if ($change['change_type'] === 'substituted' && $change['substitute_teacher_id'] === null) {
                throw new AttendanceMaterializationClosureUnavailable('substitution_teacher_missing');
            }
            $changesByDate[$change['date']][] = $change;
            if ($change['timetable_entry_id'] !== null) {
                $changesByEntryAndDate[$change['timetable_entry_id'].':'.$change['date']][] = $change;
            }
            if ($change['change_type'] === 'moved' && $change['moved_to_date'] !== null) {
                $incomingByTargetDate[$change['moved_to_date']][] = $change;
                if ($change['date'] >= $startsOn && $change['date'] <= $endsOn) {
                    $outgoingMoves[] = $change;
                }
                if ($change['moved_to_date'] >= $startsOn && $change['moved_to_date'] <= $endsOn) {
                    $incomingMoves[] = $change;
                }
            }
        }

        $slots = [];
        $unresolvedCrossClassSlots = [];
        $gaps = [];

        for ($cursor = CarbonImmutable::parse($startsOn); $cursor->toDateString() <= $endsOn; $cursor = $cursor->addDay()) {
            $date = $cursor->toDateString();
            $weekday = $cursor->dayOfWeekIso;
            $dayCalendar = $calendarDaysByDate[$date] ?? [];
            $dayChanges = $changesByDate[$date] ?? [];
            $dayIncoming = $incomingByTargetDate[$date] ?? [];

            foreach ($entries as $entry) {
                if ($entry['valid_from'] > $date || ($entry['valid_to'] !== null && $entry['valid_to'] < $date)) {
                    continue;
                }
                $subjectId = $entry['class_subject_id'];
                $audience = $scheduleAudiences[$subjectId] ?? null;
                if ($audience === null) {
                    continue;
                }
                if ($entry['class_id'] !== $audience->classId || $entry['group_id'] !== $audience->groupId) {
                    throw new AttendanceMaterializationClosureUnavailable('timetable_entry_audience_mismatch');
                }
                $policy = $this->calendarPolicy->resolve(audience: $audience, days: $dayCalendar, weekday: $weekday);
                if (! $policy['allowed'] || (int) $entry['weekday'] !== $policy['weekday']) {
                    continue;
                }
                if (! $this->matchesParity($entry, $audience, $startsOn, $date, $parityRule, $gaps)) {
                    continue;
                }
                $entryChanges = $changesByEntryAndDate[$entry['id'].':'.$date] ?? [];
                $moveCount = count(array_filter($entryChanges, static fn (array $c): bool => $c['change_type'] === 'moved'));
                if ($moveCount > 1) {
                    throw new AttendanceMaterializationClosureUnavailable('ambiguous_lesson_move');
                }
                if ($moveCount === 1) {
                    continue;
                }
                $slot = $this->makeSlot(
                    entry: $entry,
                    audience: $audience,
                    applicability: $applicabilities[$subjectId],
                    changes: $entryChanges,
                    date: $date,
                    mode: (string) $policy['mode'],
                );
                if ($slot->applicability === 'unresolved_cross_class_group') {
                    $unresolvedCrossClassSlots[] = $slot;
                    $gaps[] = 'cross_class_group_applicability_unqualified';
                } else {
                    $slots[] = $slot;
                }
            }

            foreach ($dayIncoming as $move) {
                $entry = $entriesById[$move['timetable_entry_id']] ?? null;
                if ($entry === null) {
                    throw new AttendanceMaterializationClosureUnavailable('moved_lesson_entry_missing');
                }
                $subjectId = $entry['class_subject_id'];
                $audience = $scheduleAudiences[$subjectId] ?? null;
                if ($audience === null) {
                    continue;
                }
                $sourceDate = $move['date'];
                $sourceWeekday = CarbonImmutable::parse($sourceDate)->dayOfWeekIso;
                $sourcePolicy = $this->calendarPolicy->resolve(audience: $audience, days: $calendarDaysByDate[$sourceDate] ?? [], weekday: $sourceWeekday);
                $targetPolicy = $this->calendarPolicy->resolve(audience: $audience, days: $dayCalendar, weekday: $weekday);
                if (! $sourcePolicy['allowed'] || ! $targetPolicy['allowed']
                    || (int) $entry['weekday'] !== $sourcePolicy['weekday']
                    || $entry['valid_from'] > $sourceDate
                    || ($entry['valid_to'] !== null && $entry['valid_to'] < $sourceDate)
                    || ! $this->matchesParity($entry, $audience, $startsOn, $sourceDate, $parityRule, $gaps)) {
                    continue;
                }
                $sourceEntryChanges = $changesByEntryAndDate[$entry['id'].':'.$sourceDate] ?? [];
                $moveCount = count(array_filter($sourceEntryChanges, static fn (array $c): bool => $c['change_type'] === 'moved'));
                if ($moveCount !== 1) {
                    throw new AttendanceMaterializationClosureUnavailable('ambiguous_lesson_move');
                }
                $slot = $this->makeSlot(
                    entry: $entry,
                    audience: $audience,
                    applicability: $applicabilities[$subjectId],
                    changes: $sourceEntryChanges,
                    date: $date,
                    mode: (string) $targetPolicy['mode'],
                    periodId: $move['period_id'] ?? $entry['period_id'],
                    sourceDate: $sourceDate,
                );
                if ($slot->applicability === 'unresolved_cross_class_group') {
                    $unresolvedCrossClassSlots[] = $slot;
                    $gaps[] = 'cross_class_group_applicability_unqualified';
                } else {
                    $slots[] = $slot;
                }
            }

            foreach ($dayChanges as $change) {
                if ($change['change_type'] !== 'added') {
                    continue;
                }
                $subjectId = $change['class_subject_id'];
                if ($subjectId === null) {
                    throw new AttendanceMaterializationClosureUnavailable('added_lesson_subject_missing');
                }
                $audience = $scheduleAudiences[$subjectId] ?? null;
                if ($audience === null) {
                    continue;
                }
                $policy = $this->calendarPolicy->resolve(audience: $audience, days: $dayCalendar, weekday: $weekday);
                if (! $policy['allowed']) {
                    continue;
                }
                $slot = new TimetableMaterializationSlot(
                    date: $date,
                    classSubjectId: $audience->subjectId,
                    classId: $audience->classId,
                    groupId: $audience->groupId,
                    periodId: $change['period_id'],
                    timetableEntryId: null,
                    plannedTeacherId: $change['substitute_teacher_id'] ?? $audience->teacherId,
                    roomId: $change['room_id'],
                    status: 'planned',
                    deliveryMode: (string) $policy['mode'],
                    applicability: $applicabilities[$subjectId],
                );
                if ($slot->applicability === 'unresolved_cross_class_group') {
                    $unresolvedCrossClassSlots[] = $slot;
                    $gaps[] = 'cross_class_group_applicability_unqualified';
                } else {
                    $slots[] = $slot;
                }
            }
        }

        return new TimetableMaterializationManifest(
            selection: $context->selection,
            contextRevision: $context->revision,
            teachingRevision: $teaching->revision,
            parityRule: $parityRule,
            startsOn: $startsOn,
            endsOn: $endsOn,
            slots: $slots,
            unresolvedCrossClassSlots: $unresolvedCrossClassSlots,
            outgoingMoves: $outgoingMoves,
            incomingMoves: $incomingMoves,
            dependencies: [
                'entries' => $entries,
                'changes' => $changes,
            ],
            captureCut: $captureCut,
            gaps: $gaps,
            observedAt: $observedAt,
            fetchedAt: $fetchedAt,
        );
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<string>  $gaps
     */
    private function matchesParity(
        array $entry,
        ScheduleAudience $audience,
        string $termStartsOn,
        string $date,
        string $rule,
        array &$gaps,
    ): bool {
        if ($entry['week_parity'] === 'any') {
            return true;
        }
        $day = CarbonImmutable::parse($date);
        if ($rule === 'term_relative') {
            if ($audience->grade === null) {
                $gaps[] = 'cross_class_group_term_relative_parity_unresolved';

                return false;
            }
            $weekNumber = intdiv(
                (int) CarbonImmutable::parse($termStartsOn)->startOfWeek()->diffInDays($day->startOfWeek(), absolute: true),
                7,
            ) + 1;
        } else {
            $weekNumber = (int) $day->format('W');
        }

        return $entry['week_parity'] === ($weekNumber % 2 === 0 ? 'even' : 'odd');
    }

    /**
     * @param  array<string, mixed>  $entry
     * @param  list<array<string, mixed>>  $changes
     */
    private function makeSlot(
        array $entry,
        ScheduleAudience $audience,
        string $applicability,
        array $changes,
        string $date,
        string $mode,
        ?string $periodId = null,
        ?string $sourceDate = null,
    ): TimetableMaterializationSlot {
        $teacher = $entry['teacher_id'] ?? $audience->teacherId;
        $room = $entry['room_id'];
        $status = 'planned';
        foreach ($changes as $change) {
            if ($change['change_type'] === 'cancelled') {
                $status = 'cancelled';
            } elseif ($change['change_type'] === 'substituted') {
                $teacher = $change['substitute_teacher_id'];
            } elseif ($change['change_type'] === 'room_changed') {
                $room = $change['room_id'];
            }
        }

        return new TimetableMaterializationSlot(
            date: $date,
            classSubjectId: $audience->subjectId,
            classId: $audience->classId,
            groupId: $audience->groupId,
            periodId: $periodId ?? $entry['period_id'],
            timetableEntryId: $entry['id'],
            plannedTeacherId: $teacher,
            roomId: $room,
            status: $status,
            deliveryMode: $mode,
            applicability: $applicability,
            sourceDate: $sourceDate,
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function collectEntries(Builder $query, array &$entries, int $rowLimit): void
    {
        foreach ($query->orderBy('id')->limit($rowLimit + 1)->get() as $row) {
            $attrs = $row->getAttributes();
            foreach ($attrs as $key => $value) {
                $attrs[$key] = match (true) {
                    $value === null => null,
                    $key === 'weekday' => (int) $value,
                    in_array($key, ['created_at', 'updated_at'], true) => $this->instant((string) $value),
                    default => (string) $value,
                };
            }
            $entries[$attrs['id']] = $attrs;
            if (count($entries) > $rowLimit) {
                throw new AttendanceMaterializationClosureUnavailable('timetable_entry_scan_limit');
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $changes
     */
    private function collectChanges(Builder $query, array &$changes, int $rowLimit): void
    {
        foreach ($query->orderBy('created_at')->orderBy('id')->limit($rowLimit + 1)->get() as $row) {
            $attrs = $row->getAttributes();
            foreach ($attrs as $key => $value) {
                $attrs[$key] = match (true) {
                    $value === null => null,
                    in_array($key, ['created_at', 'updated_at'], true) => $this->instant((string) $value),
                    default => (string) $value,
                };
            }
            $changes[$attrs['id']] = $attrs;
            if (count($changes) > $rowLimit) {
                throw new AttendanceMaterializationClosureUnavailable('lesson_change_scan_limit');
            }
        }
    }

    private function resolveParityRule(string $schoolId): string
    {
        try {
            $rule = $this->settings->resolve(key: 'sch.week_parity_rule', scopeIds: ['school' => $schoolId]);
            if (is_string($rule) && in_array($rule, ['iso_calendar_week', 'term_relative'], true)) {
                return $rule;
            }
        } catch (Throwable) {
            return 'iso_calendar_week';
        }

        throw new AttendanceMaterializationClosureUnavailable('materialization_parity_rule_invalid');
    }

    private function instant(string $value): string
    {
        return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }
}
