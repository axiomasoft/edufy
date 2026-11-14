<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use LogicException;
use SchoolOrg\Contracts\ScheduleAudience;
use SchoolOrg\Contracts\ScheduleCalendarDay;
use SchoolOrg\Contracts\ScheduleSource;
use Timetable\Contracts\SessionCandidate;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

final readonly class BuildSessionCandidates
{
    public function __construct(private ScheduleSource $source, private CalendarPolicy $calendar) {}

    /** @return list<SessionCandidate> */
    public function forDate(string $date, string $parityRule): array
    {
        /** @var array<string, list<ScheduleCalendarDay>> $calendarDays */
        $calendarDays = [$date => $this->source->calendar(date: $date)];
        $changes = LessonChange::query()->where('date', $date)->orderBy('created_at')->orderBy('id')->get();
        $incoming = LessonChange::query()->where('moved_to_date', $date)->orderBy('created_at')->orderBy('id')->get();
        $result = [];
        TimetableEntry::query()->where('valid_from', '<=', $date)
            ->orderBy('id')
            ->chunkById(count: 200, callback: function (EloquentCollection $entries) use ($date, $parityRule, $calendarDays, $changes, &$result): void {
                /** @var EloquentCollection<int, TimetableEntry> $entries */
                /** @var array<string, ScheduleAudience> $audiences */
                $audiences = $this->source->audiences(subjectIds: $this->subjectIdsFromEntries(entries: $entries));
                foreach ($entries as $entry) {
                    if ($entry->valid_to !== null && $entry->valid_to->toDateString() < $date) {
                        continue;
                    }
                    $subjectId = $entry->class_subject_id ?? throw new LogicException('Запись сетки требует преподавание.');
                    $audience = $this->audience(audiences: $audiences, subjectId: $subjectId);
                    /** @var array{allowed: bool, weekday: int, mode: string} $policy */
                    $policy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$date], weekday: CarbonImmutable::parse($date)->dayOfWeekIso);
                    if (! $policy['allowed'] || (int) $entry->weekday !== $policy['weekday'] || ! $this->matchesParity(entry: $entry, audience: $audience, date: $date, rule: $parityRule)) {
                        continue;
                    }
                    $entryChanges = $changes->where('timetable_entry_id', $entry->id);
                    if ($entryChanges->contains(fn (LessonChange $change): bool => $change->change_type->value === 'moved')) {
                        continue;
                    }
                    $result[] = $this->candidate(entry: $entry, audience: $audience, changes: $this->lessonChangeList(changes: $entryChanges), mode: $this->calendarMode(policy: $policy));
                }
            });
        foreach ($incoming as $move) {
            $sourceDate = $move->date->toDateString();
            $calendarDays[$sourceDate] ??= $this->source->calendar(date: $sourceDate);
        }
        foreach ($incoming->chunk(200) as $moves) {
            $entries = TimetableEntry::query()->whereIn('id', $moves->pluck('timetable_entry_id')->all())->get()->keyBy('id');
            /** @var array<string, ScheduleAudience> $audiences */
            $audiences = $this->source->audiences(subjectIds: $this->subjectIdsFromEntries(entries: $entries));
            $sourceChanges = LessonChange::query()->whereIn('date', $moves->pluck('date')->map(function (mixed $day): string {
                if ($day instanceof \DateTimeInterface) {
                    return $day->format('Y-m-d');
                }
                if (! is_string($day)) {
                    throw new LogicException('Дата переноса должна быть строкой или DateTimeInterface.');
                }

                return $day;
            })->unique()->all())
                ->whereIn('timetable_entry_id', $entries->keys()->all())->orderBy('created_at')->orderBy('id')->get();
            foreach ($moves as $move) {
                $entry = $entries->get($move->timetable_entry_id) ?? throw new LogicException('Перенос требует доступную запись сетки.');
                $subjectId = $entry->class_subject_id ?? throw new LogicException('Запись сетки требует преподавание.');
                $audience = $this->audience(audiences: $audiences, subjectId: $subjectId);
                $sourceDate = $move->date->toDateString();
                $sourcePolicy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$sourceDate], weekday: CarbonImmutable::parse($sourceDate)->dayOfWeekIso);
                $targetPolicy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$date], weekday: CarbonImmutable::parse($date)->dayOfWeekIso);
                if (! $sourcePolicy['allowed'] || ! $targetPolicy['allowed'] || (int) $entry->weekday !== $sourcePolicy['weekday']
                    || $entry->valid_from->toDateString() > $sourceDate || ($entry->valid_to !== null && $entry->valid_to->toDateString() < $sourceDate)
                    || ! $this->matchesParity(entry: $entry, audience: $audience, date: $sourceDate, rule: $parityRule)) {
                    continue;
                }
                $entryChanges = $sourceChanges->filter(fn (LessonChange $change): bool => $change->timetable_entry_id === $entry->id && $change->date->toDateString() === $sourceDate);
                if ($entryChanges->filter(fn (LessonChange $change): bool => $change->change_type->value === 'moved')->count() !== 1) {
                    throw new LogicException('У исходного урока должен быть ровно один перенос.');
                }
                $result[] = $this->candidate(entry: $entry, audience: $audience, changes: $this->lessonChangeList(changes: $entryChanges), mode: $this->calendarMode(policy: $targetPolicy), periodId: $move->period_id ?? $entry->period_id);
            }
        }
        foreach ($changes->filter(fn (LessonChange $change): bool => $change->change_type->value === 'added')->chunk(200) as $added) {
            /** @var array<string, ScheduleAudience> $audiences */
            $audiences = $this->source->audiences(subjectIds: ModelSnapshot::stringList($added->pluck('class_subject_id')->all()));
            foreach ($added as $change) {
                $subjectId = $change->class_subject_id ?? throw new LogicException('Добавление требует преподавание.');
                $audience = $this->audience(audiences: $audiences, subjectId: $subjectId);
                $policy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$date], weekday: CarbonImmutable::parse($date)->dayOfWeekIso);
                if ($policy['allowed']) {
                    $result[] = new SessionCandidate(classSubjectId: $audience->subjectId, classId: $audience->classId, groupId: $audience->groupId,
                        timetableEntryId: null, periodId: $change->period_id, plannedTeacherId: $change->substitute_teacher_id ?? $audience->teacherId,
                        roomId: $change->room_id, deliveryMode: $this->calendarMode(policy: $policy));
                }
            }
        }

        return $result;
    }

    private function matchesParity(TimetableEntry $entry, ScheduleAudience $audience, string $date, string $rule): bool
    {
        $day = CarbonImmutable::parse($date);
        $weekNumber = match ($rule) {
            'term_relative' => intdiv(
                (int) CarbonImmutable::parse($this->source->termStartsOn(audience: $audience, date: $date))
                    ->startOfWeek()
                    ->diffInDays($day->startOfWeek(), absolute: true),
                7,
            ) + 1,
            'iso_calendar_week' => (int) $day->format('W'),
            default => throw new LogicException('Неизвестное правило чётности недели.'),
        };

        return $entry->week_parity->value === 'any' || $entry->week_parity->value === ($weekNumber % 2 === 0 ? 'even' : 'odd');
    }

    /** @param list<LessonChange> $changes */
    private function candidate(TimetableEntry $entry, ScheduleAudience $audience, array $changes, string $mode, ?string $periodId = null): SessionCandidate
    {
        $teacher = $entry->teacher_id ?? $audience->teacherId;
        $room = $entry->room_id;
        $status = 'planned';
        foreach ($changes as $change) {
            // Eloquent enum хранит те же значения, что замороженный change_type.
            $type = $change->change_type->value;
            if ($type === 'cancelled') {
                $status = 'cancelled';
            } elseif ($type === 'substituted') {
                $teacher = $change->substitute_teacher_id ?? throw new LogicException('Замена требует учителя.');
            } elseif ($type === 'room_changed') {
                $room = $change->room_id;
            }
        }

        return new SessionCandidate(classSubjectId: $audience->subjectId, classId: $audience->classId, groupId: $audience->groupId,
            timetableEntryId: $entry->id, periodId: $periodId ?? $entry->period_id, plannedTeacherId: $teacher, roomId: $room,
            status: $status, deliveryMode: $mode);
    }

    /**
     * @param  EloquentCollection<int, TimetableEntry>  $entries
     * @return list<string>
     */
    private function subjectIdsFromEntries(EloquentCollection $entries): array
    {
        return ModelSnapshot::stringList($entries->pluck('class_subject_id')->unique()->values()->all());
    }

    /**
     * @param  array<string, ScheduleAudience>  $audiences
     */
    private function audience(array $audiences, string $subjectId): ScheduleAudience
    {
        return $audiences[$subjectId] ?? throw new LogicException('Преподавание записи сетки недоступно.');
    }

    /**
     * @param  array<string, mixed>  $policy
     */
    private function calendarMode(array $policy): string
    {
        $mode = $policy['mode'];
        if (! is_string($mode)) {
            throw new LogicException('Режим календаря должен быть строкой.');
        }

        return $mode;
    }

    /**
     * @param  Collection<int, LessonChange>  $changes
     * @return list<LessonChange>
     */
    private function lessonChangeList(Collection $changes): array
    {
        return array_values($changes->all());
    }
}
