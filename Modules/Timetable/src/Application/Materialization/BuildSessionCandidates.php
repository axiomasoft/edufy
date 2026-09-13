<?php

declare(strict_types=1);

namespace Timetable\Application\Materialization;

use Carbon\CarbonImmutable;
use LogicException;
use SchoolOrg\Contracts\ScheduleAudience;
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
        $calendarDays = [$date => $this->source->calendar(date: $date)];
        $changes = LessonChange::query()->where('date', $date)->orderBy('created_at')->orderBy('id')->get();
        $incoming = LessonChange::query()->where('moved_to_date', $date)->orderBy('created_at')->orderBy('id')->get();
        $result = [];
        TimetableEntry::query()->where('valid_from', '<=', $date)
            ->orderBy('id')
            ->chunkById(count: 200, callback: function ($entries) use ($date, $parityRule, $calendarDays, $changes, &$result): void {
                $audiences = $this->source->audiences(subjectIds: $entries->pluck('class_subject_id')->unique()->all());
                foreach ($entries as $entry) {
                    if ($entry->valid_to !== null && $entry->valid_to->toDateString() < $date) {
                        continue;
                    }
                    $audience = $audiences[$entry->class_subject_id] ?? throw new LogicException('Преподавание записи сетки недоступно.');
                    $policy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$date], weekday: CarbonImmutable::parse($date)->dayOfWeekIso);
                    if (! $policy['allowed'] || (int) $entry->weekday !== $policy['weekday'] || ! $this->matchesParity(entry: $entry, audience: $audience, date: $date, rule: $parityRule)) {
                        continue;
                    }
                    $entryChanges = $changes->where('timetable_entry_id', $entry->id);
                    if ($entryChanges->contains(fn (LessonChange $change): bool => $change->change_type->value === 'moved')) {
                        continue;
                    }
                    $result[] = $this->candidate(entry: $entry, audience: $audience, changes: $entryChanges->all(), mode: $policy['mode']);
                }
            });
        foreach ($incoming as $move) {
            $sourceDate = $move->date->toDateString();
            $calendarDays[$sourceDate] ??= $this->source->calendar(date: $sourceDate);
        }
        foreach ($incoming->chunk(200) as $moves) {
            $entries = TimetableEntry::query()->whereIn('id', $moves->pluck('timetable_entry_id')->all())->get()->keyBy('id');
            $audiences = $this->source->audiences(subjectIds: $entries->pluck('class_subject_id')->unique()->all());
            $sourceChanges = LessonChange::query()->whereIn('date', $moves->pluck('date')->map(fn ($day) => $day->toDateString())->unique()->all())
                ->whereIn('timetable_entry_id', $entries->keys()->all())->orderBy('created_at')->orderBy('id')->get();
            foreach ($moves as $move) {
                $entry = $entries->get($move->timetable_entry_id) ?? throw new LogicException('Перенос требует доступную запись сетки.');
                $audience = $audiences[$entry->class_subject_id];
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
                $result[] = $this->candidate(entry: $entry, audience: $audience, changes: $entryChanges->all(), mode: $targetPolicy['mode'], periodId: $move->period_id ?? $entry->period_id);
            }
        }
        foreach ($changes->filter(fn (LessonChange $change): bool => $change->change_type->value === 'added')->chunk(200) as $added) {
            $audiences = $this->source->audiences(subjectIds: $added->pluck('class_subject_id')->unique()->all());
            foreach ($added as $change) {
                $audience = $audiences[$change->class_subject_id] ?? throw new LogicException('Добавление требует доступное преподавание.');
                $policy = $this->calendar->resolve(audience: $audience, days: $calendarDays[$date], weekday: CarbonImmutable::parse($date)->dayOfWeekIso);
                if ($policy['allowed']) {
                    $result[] = new SessionCandidate(classSubjectId: $audience->subjectId, classId: $audience->classId, groupId: $audience->groupId,
                        timetableEntryId: null, periodId: $change->period_id, plannedTeacherId: $change->substitute_teacher_id ?? $audience->teacherId,
                        roomId: $change->room_id, deliveryMode: $policy['mode']);
                }
            }
        }

        return $result;
    }

    private function matchesParity(TimetableEntry $entry, ScheduleAudience $audience, string $date, string $rule): bool
    {
        $day = CarbonImmutable::parse($date);
        if ($rule === 'term_relative') {
            $start = CarbonImmutable::parse($this->source->termStartsOn(audience: $audience, date: $date));
            $week = intdiv((int) $start->startOfWeek()->diffInDays($day->startOfWeek()), 7) + 1;
        } elseif ($rule === 'iso_calendar_week') {
            $week = $day->isoWeek();
        } else {
            throw new LogicException('Неизвестное правило чётности недели.');
        }

        return $entry->week_parity->value === 'any' || $entry->week_parity->value === ($week % 2 === 0 ? 'even' : 'odd');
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
}
