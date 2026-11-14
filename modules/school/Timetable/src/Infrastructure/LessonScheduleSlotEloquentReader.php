<?php

declare(strict_types=1);

namespace Timetable\Infrastructure;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Timetable\Contracts\LessonSchedulePolicyPort;
use Timetable\Contracts\LessonScheduleSlotObservation;
use Timetable\Contracts\LessonScheduleSlotReader;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final readonly class LessonScheduleSlotEloquentReader implements LessonScheduleSlotReader
{
    public function __construct(
        private TenantContext $tenant,
        private LessonSchedulePolicyPort $policy,
    ) {}

    public function read(
        string $actorId,
        string $learnerId,
        string $schoolId,
        string $classSubjectId,
        string $lessonDate,
        ?string $periodId = null,
        ?string $expectedScheduleRevision = null,
    ): LessonScheduleSlotObservation {
        $this->tenant->assertKey(new TenantKey('school', $schoolId));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $lessonDate) !== 1) {
            throw new InvalidArgumentException('Lesson date must be an ISO local date YYYY-MM-DD.');
        }

        $db = DB::connection();
        if ($db->transactionLevel() !== 0 || $db->getDriverName() !== 'pgsql') {
            throw new LogicException('Lesson schedule slot observation requires its own PostgreSQL transaction outside open locks.');
        }

        $policyDecision = $this->policy->resolveSchedulePolicy(
            actorId: $actorId,
            learnerId: $learnerId,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            lessonDate: $lessonDate,
            periodId: $periodId,
        );

        $validToRule = (string) ($policyDecision['valid_to_rule'] ?? 'exclusive');
        if (! in_array($validToRule, ['exclusive', 'inclusive'], true)) {
            throw new InvalidArgumentException('Unsupported valid_to boundary rule.');
        }

        if (! ($policyDecision['allowed'] ?? false)) {
            return new LessonScheduleSlotObservation(
                status: 'denied',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', "denied:{$schoolId}:{$classSubjectId}:{$lessonDate}"),
                observedAt: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
                reason: $policyDecision['reason'] ?? 'schedule_policy_denied',
            );
        }

        $timezone = $policyDecision['timezone'] ?? 'Europe/Moscow';
        if (! is_string($timezone) || $timezone === '' || $timezone === 'unknown') {
            return new LessonScheduleSlotObservation(
                status: 'unavailable',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', "unknown_timezone:{$schoolId}:{$classSubjectId}:{$lessonDate}"),
                observedAt: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
                reason: 'unknown_timezone',
            );
        }

        if (($policyDecision['schedule_complete'] ?? true) === false) {
            return new LessonScheduleSlotObservation(
                status: 'unavailable',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', "incomplete_schedule:{$schoolId}:{$classSubjectId}:{$lessonDate}"),
                observedAt: (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z'),
                reason: 'incomplete_schedule',
            );
        }

        $weekday = CarbonImmutable::parse($lessonDate)->dayOfWeekIso;

        [$entries, $changes, $periods, $observedAt] = $db->transaction(
            function () use ($db, $schoolId, $classSubjectId, $lessonDate, $weekday, $periodId): array {
                $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $observedRaw = (string) $db->selectOne('SELECT statement_timestamp() AS observed_at', [], false)->observed_at;
                $observedAt = (new DateTimeImmutable($observedRaw))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');

                $entryQuery = TimetableEntry::query()->useWritePdo()
                    ->where('school_id', $schoolId)
                    ->where('class_subject_id', $classSubjectId)
                    ->where('weekday', $weekday)
                    ->orderBy('valid_from')
                    ->orderBy('id');
                if ($periodId !== null) {
                    $entryQuery->where('period_id', $periodId);
                }
                $entries = $entryQuery->get()->all();

                $entryIds = array_map(static fn (TimetableEntry $e): string => (string) $e->id, $entries);
                $changes = [];
                if ($entryIds !== []) {
                    foreach (LessonChange::query()->useWritePdo()
                        ->where('school_id', $schoolId)
                        ->whereIn('timetable_entry_id', $entryIds)
                        ->orderBy('created_at')
                        ->orderBy('id')
                        ->get() as $candidateChange) {
                        if ($candidateChange->date->toDateString() === $lessonDate
                            || $candidateChange->moved_to_date?->toDateString() === $lessonDate) {
                            $changes[] = $candidateChange;
                        }
                    }
                }

                // Also load any incoming moved changes targeting $lessonDate for this subject whose entry is on another weekday.
                $incomingMoved = LessonChange::query()->useWritePdo()
                    ->where('school_id', $schoolId)
                    ->where('moved_to_date', $lessonDate)
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get()
                    ->all();
                $missingMoveIds = [];
                foreach ($incomingMoved as $move) {
                    $moveEntryId = $move->timetable_entry_id;
                    if (is_string($moveEntryId) && $moveEntryId !== '' && ! in_array($moveEntryId, $entryIds, true)) {
                        $missingMoveIds[$moveEntryId] = true;
                    }
                }
                $movedEntries = $missingMoveIds === []
                    ? []
                    : TimetableEntry::query()->useWritePdo()
                        ->where('school_id', $schoolId)
                        ->where('class_subject_id', $classSubjectId)
                        ->whereIn('id', array_keys($missingMoveIds))
                        ->get()
                        ->keyBy(fn (TimetableEntry $entry): string => (string) $entry->id)
                        ->all();
                foreach ($incomingMoved as $move) {
                    $moveEntryId = $move->timetable_entry_id;
                    if (! is_string($moveEntryId) || $moveEntryId === '' || in_array($moveEntryId, $entryIds, true)) {
                        continue;
                    }
                    $movedEntry = $movedEntries[$moveEntryId] ?? null;
                    if ($movedEntry !== null) {
                        $entries[] = $movedEntry;
                        $entryIds[] = (string) $movedEntry->id;
                        $changes[] = $move;
                    }
                }

                $periodIds = array_values(array_unique(array_filter([
                    $periodId,
                    ...array_map(static fn (TimetableEntry $e): string => (string) $e->period_id, $entries),
                    ...array_map(static fn (LessonChange $c): ?string => $c->period_id, $changes),
                ])));

                $periods = [];
                if ($periodIds !== []) {
                    foreach (Period::query()->useWritePdo()->where('school_id', $schoolId)->whereIn('id', $periodIds)->get() as $p) {
                        $periods[(string) $p->id] = $p;
                    }
                }

                return [$entries, $changes, $periods, $observedAt];
            },
        );

        // Evaluate entries against valid_from / valid_to and validToRule.
        $activeEntries = [];
        $expiredOnExclusiveBoundary = false;
        foreach ($entries as $entry) {
            if ((int) $entry->weekday !== $weekday) {
                continue;
            }
            $from = $entry->valid_from->toDateString();
            $to = $entry->valid_to?->toDateString();
            if ($from > $lessonDate) {
                continue;
            }
            if ($to !== null) {
                if ($to < $lessonDate) {
                    continue;
                }
                if ($to === $lessonDate && $validToRule === 'exclusive') {
                    $expiredOnExclusiveBoundary = true;

                    continue;
                }
            }
            $activeEntries[] = $entry;
        }

        // Check incoming moves targeting $lessonDate (including moves originating on valid_to under exclusive policy!).
        $entriesById = [];
        foreach ($entries as $e) {
            $entriesById[(string) $e->id] = $e;
        }
        $incomingMove = null;
        $incomingEntryIds = [];
        foreach ($changes as $change) {
            if ($change->change_type->value === 'moved' && $change->moved_to_date?->toDateString() === $lessonDate) {
                $sourceEntry = is_string($change->timetable_entry_id) ? ($entriesById[$change->timetable_entry_id] ?? null) : null;
                if ($sourceEntry !== null) {
                    $targetPeriod = $change->period_id ?? $sourceEntry->period_id;
                    if ($periodId !== null && $targetPeriod !== $periodId) {
                        continue;
                    }
                    $sourceDate = $change->date->toDateString();
                    $sourceTo = $sourceEntry->valid_to?->toDateString();
                    if ($sourceTo !== null && $sourceTo === $sourceDate && $validToRule === 'exclusive') {
                        return new LessonScheduleSlotObservation(
                            status: 'conflict',
                            schoolId: $schoolId,
                            classSubjectId: $classSubjectId,
                            lessonDate: $lessonDate,
                            periodId: $change->period_id ?? $sourceEntry->period_id,
                            timetableEntryId: (string) $sourceEntry->id,
                            plannedTeacherId: $sourceEntry->teacher_id,
                            effectiveTeacherId: null,
                            startsAt: null,
                            endsAt: null,
                            validToRule: $validToRule,
                            scheduleRevision: hash('sha256', "moved_origin_exclusive:{$sourceEntry->id}:{$sourceDate}"),
                            observedAt: $observedAt,
                            reason: 'moved_origin_on_exclusive_valid_to',
                        );
                    }
                    $incomingEntryIds[(string) $sourceEntry->id] = true;
                    $incomingMove = [$sourceEntry, $change];
                }
            }
        }

        if (count($activeEntries) > 1) {
            // Under inclusive valid_to, adjacent entries where predecessor valid_to == lessonDate and successor valid_from == lessonDate conflict!
            return new LessonScheduleSlotObservation(
                status: 'conflict',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', 'adjacent_conflict:'.json_encode(array_map(static fn (TimetableEntry $e): string => (string) $e->id, $activeEntries))),
                observedAt: $observedAt,
                reason: 'valid_to_adjacent_entry_conflict',
            );
        }

        $occupiedIds = [];
        foreach ($activeEntries as $activeEntry) {
            // Keep the legacy observation for a changed slot, but cancelled and outgoing
            // occurrences do not occupy it when checking an incoming move.
            $occupiesSlot = true;
            foreach ($changes as $change) {
                if ((string) $change->timetable_entry_id === (string) $activeEntry->id
                    && $change->date->toDateString() === $lessonDate
                    && in_array($change->change_type->value, ['cancelled', 'moved'], true)) {
                    $occupiesSlot = false;
                    break;
                }
            }
            if ($occupiesSlot) {
                $occupiedIds[(string) $activeEntry->id] = true;
            }
        }
        foreach (array_keys($incomingEntryIds) as $incomingEntryId) {
            $occupiedIds[$incomingEntryId] = true;
        }
        if (count($occupiedIds) > 1) {
            $overlapIds = array_keys($occupiedIds);
            sort($overlapIds, SORT_STRING);

            return new LessonScheduleSlotObservation(
                status: 'conflict',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', 'slot_overlap:'.json_encode($overlapIds)),
                observedAt: $observedAt,
                reason: 'overlapping_schedule_slots',
            );
        }

        if ($activeEntries === [] && $incomingMove === null) {
            $reason = $expiredOnExclusiveBoundary ? 'valid_to_exclusive_expired' : 'no_slot_on_date';

            return new LessonScheduleSlotObservation(
                status: 'complete_empty',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $periodId,
                timetableEntryId: null,
                plannedTeacherId: null,
                effectiveTeacherId: null,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', "complete_empty:{$schoolId}:{$classSubjectId}:{$lessonDate}:{$validToRule}:{$reason}"),
                observedAt: $observedAt,
                reason: $reason,
            );
        }

        /** @var TimetableEntry $entry */
        $entry = $activeEntries[0] ?? $incomingMove[0];
        $effectivePeriodId = $incomingMove !== null ? ($incomingMove[1]->period_id ?? (string) $entry->period_id) : (string) $entry->period_id;
        /** @var Period|null $period */
        $period = $periods[$effectivePeriodId] ?? null;

        if ($period === null || trim((string) $period->starts_at) === '' || trim((string) $period->ends_at) === '') {
            return new LessonScheduleSlotObservation(
                status: 'unavailable',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $effectivePeriodId,
                timetableEntryId: (string) $entry->id,
                plannedTeacherId: $entry->teacher_id,
                effectiveTeacherId: $entry->teacher_id,
                startsAt: null,
                endsAt: null,
                validToRule: $validToRule,
                scheduleRevision: hash('sha256', "unknown_period_time:{$entry->id}:{$effectivePeriodId}"),
                observedAt: $observedAt,
                reason: 'unknown_period_time',
            );
        }

        $status = 'planned';
        $effectiveTeacherId = $entry->teacher_id;
        $movedToDate = null;
        $movedToPeriodId = null;
        $reason = null;
        $changeSummary = [];

        foreach ($changes as $change) {
            if ((string) $change->timetable_entry_id !== (string) $entry->id) {
                continue;
            }
            $changeType = $change->change_type->value;
            $changeSummary[] = [
                'id' => (string) $change->id,
                'type' => $changeType,
                'date' => $change->date->toDateString(),
                'moved_to_date' => $change->moved_to_date?->toDateString(),
                'period_id' => $change->period_id,
                'substitute_teacher_id' => $change->substitute_teacher_id,
                'updated_at' => (string) $change->getRawOriginal('updated_at'),
            ];
            if ($change->date->toDateString() === $lessonDate) {
                if ($changeType === 'cancelled') {
                    $status = 'cancelled';
                    $reason = 'slot_cancelled';
                } elseif ($changeType === 'moved') {
                    $status = 'moved';
                    $movedToDate = $change->moved_to_date?->toDateString();
                    $movedToPeriodId = $change->period_id ?? (string) $entry->period_id;
                    $reason = 'slot_moved';
                } elseif ($changeType === 'substituted') {
                    $status = 'substituted';
                    $effectiveTeacherId = $change->substitute_teacher_id;
                }
            }
        }

        $scheduleRevision = hash('sha256', (string) json_encode([
            'school_id' => $schoolId,
            'class_subject_id' => $classSubjectId,
            'lesson_date' => $lessonDate,
            'valid_to_rule' => $validToRule,
            'entry_id' => (string) $entry->id,
            'period_id' => $effectivePeriodId,
            'starts_at' => (string) $period->starts_at,
            'ends_at' => (string) $period->ends_at,
            'planned_teacher_id' => $entry->teacher_id,
            'effective_teacher_id' => $effectiveTeacherId,
            'status' => $status,
            'moved_to_date' => $movedToDate,
            'moved_to_period_id' => $movedToPeriodId,
            'entry_updated_at' => (string) $entry->getRawOriginal('updated_at'),
            'changes' => $changeSummary,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        if ($expectedScheduleRevision !== null && ! hash_equals($expectedScheduleRevision, $scheduleRevision)) {
            return new LessonScheduleSlotObservation(
                status: 'conflict',
                schoolId: $schoolId,
                classSubjectId: $classSubjectId,
                lessonDate: $lessonDate,
                periodId: $effectivePeriodId,
                timetableEntryId: (string) $entry->id,
                plannedTeacherId: $entry->teacher_id,
                effectiveTeacherId: $effectiveTeacherId,
                startsAt: (string) $period->starts_at,
                endsAt: (string) $period->ends_at,
                validToRule: $validToRule,
                scheduleRevision: $scheduleRevision,
                observedAt: $observedAt,
                movedToDate: $movedToDate,
                movedToPeriodId: $movedToPeriodId,
                reason: 'schedule_revision_drift',
            );
        }

        return new LessonScheduleSlotObservation(
            status: $status,
            schoolId: $schoolId,
            classSubjectId: $classSubjectId,
            lessonDate: $lessonDate,
            periodId: $effectivePeriodId,
            timetableEntryId: (string) $entry->id,
            plannedTeacherId: $entry->teacher_id,
            effectiveTeacherId: $effectiveTeacherId,
            startsAt: (string) $period->starts_at,
            endsAt: (string) $period->ends_at,
            validToRule: $validToRule,
            scheduleRevision: $scheduleRevision,
            observedAt: $observedAt,
            movedToDate: $movedToDate,
            movedToPeriodId: $movedToPeriodId,
            reason: $reason,
        );
    }
}
