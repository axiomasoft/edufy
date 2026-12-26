<?php

declare(strict_types=1);

namespace Timetable\Domain\Invariants;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final readonly class SlotOverlapPredicate
{
    public function __construct(private ClassSubjectStudentReader $students) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ignoreEntryIds
     * @return Collection<int, SlotOverlap>
     */
    public function detect(array $attributes, array $ignoreEntryIds = []): Collection
    {
        $schoolOrg = app(SchoolClassGroupReadPort::class);
        $candidatePeriod = Period::query()->findOrFail($this->string($attributes, 'period_id'));
        $candidateSubject = $schoolOrg->findSubject($this->string($attributes, 'class_subject_id')) ?? throw new ModelNotFoundException('Class subject not found.');
        $candidateTeacherId = $this->nullableString($attributes, 'teacher_id') ?? $candidateSubject['teacher_id'];
        $candidateStudents = $this->students->studentIds(classSubjectId: $candidateSubject['id']);
        $candidateStart = CarbonImmutable::parse($this->string($attributes, 'valid_from'));
        $candidateEnd = $this->nullableDate($attributes, 'valid_to');

        return TimetableEntry::query()
            ->where(column: 'school_id', operator: '=', value: $this->string($attributes, 'school_id'))
            ->where(column: 'weekday', operator: '=', value: $this->integer($attributes, 'weekday'))
            ->when($ignoreEntryIds !== [], fn ($query) => $query->whereKeyNot($ignoreEntryIds))
            ->with('period')
            ->get()
            ->filter(function (TimetableEntry $entry) use ($attributes, $candidatePeriod, $candidateTeacherId, $candidateStudents, $candidateStart, $candidateEnd, $schoolOrg): bool {
                if (! $this->datesOverlap(
                    leftStart: $candidateStart,
                    leftEnd: $candidateEnd,
                    rightStart: $entry->valid_from,
                    rightEnd: $entry->valid_to,
                ) || ! $this->paritiesOverlap(left: $this->string($attributes, 'week_parity'), right: $entry->week_parity->value)) {
                    return false;
                }

                $period = $entry->period ?? Period::query()->findOrFail($entry->period_id);

                if (! $this->timesOverlap(
                    leftStartsAt: $candidatePeriod->starts_at,
                    leftEndsAt: $candidatePeriod->ends_at,
                    rightStartsAt: $period->starts_at,
                    rightEndsAt: $period->ends_at,
                )) {
                    return false;
                }

                $subject = $schoolOrg->findSubject($entry->class_subject_id) ?? throw new ModelNotFoundException('Class subject not found.');
                $teacherId = $entry->teacher_id ?? $subject['teacher_id'];
                $teacherConflict = $candidateTeacherId !== null && $candidateTeacherId === $teacherId;
                $roomId = $this->nullableString($attributes, 'room_id');
                $roomConflict = $roomId !== null && $roomId === $entry->room_id;
                $studentConflict = array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject['id'])) !== [];

                return $teacherConflict || $roomConflict || $studentConflict;
            })
            ->map(function (TimetableEntry $entry) use ($attributes, $candidateTeacherId, $candidateStudents, $schoolOrg): SlotOverlap {
                $subject = $schoolOrg->findSubject($entry->class_subject_id) ?? throw new ModelNotFoundException('Class subject not found.');
                $roomId = $this->nullableString($attributes, 'room_id');

                return new SlotOverlap(
                    entryId: $entry->id,
                    teacher: $candidateTeacherId !== null && $candidateTeacherId === ($entry->teacher_id ?? $subject['teacher_id']),
                    students: array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject['id'])) !== [],
                    room: $roomId !== null && $roomId === $entry->room_id,
                );
            })
            ->values();
    }

    /**
     * Compare a one-day change with the effective grid for that day. A cancelled
     * or moved lesson is absent; substitutions and room changes replace the
     * corresponding values before the conflict is evaluated.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ignoreEntryIds
     * @return Collection<int, SlotOverlap>
     */
    public function detectOnDate(array $attributes, array $ignoreEntryIds = []): Collection
    {
        $date = $this->string($attributes, 'valid_from');
        $schoolOrg = app(SchoolClassGroupReadPort::class);
        $candidatePeriod = Period::query()->findOrFail($this->string($attributes, 'period_id'));
        $candidateSubject = $schoolOrg->findSubject($this->string($attributes, 'class_subject_id')) ?? throw new ModelNotFoundException('Class subject not found.');
        $candidateTeacherId = $this->nullableString($attributes, 'teacher_id') ?? $candidateSubject['teacher_id'];
        $candidateStudents = $this->students->studentIds(classSubjectId: $candidateSubject['id']);
        $candidateRoomId = $this->nullableString($attributes, 'room_id');
        $day = CarbonImmutable::parse($date);
        $changes = LessonChange::query()
            ->where(column: 'school_id', operator: '=', value: $this->string($attributes, 'school_id'))
            ->where(column: 'date', operator: '=', value: $date)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->groupBy('timetable_entry_id');

        $weeklyEntries = TimetableEntry::query()
            ->where(column: 'school_id', operator: '=', value: $this->string($attributes, 'school_id'))
            ->where(column: 'weekday', operator: '=', value: $day->dayOfWeekIso)
            ->where(column: 'valid_from', operator: '<=', value: $date)
            ->when($ignoreEntryIds !== [], fn ($query) => $query->whereKeyNot($ignoreEntryIds))
            ->with('period')
            ->get()
            ->filter(fn (TimetableEntry $entry): bool => $entry->valid_to === null || $entry->valid_to->toDateString() >= $date)
            ->map(function (TimetableEntry $entry) use ($changes, $schoolOrg): ?array {
                $entryChanges = $changes->get($entry->id, collect());

                if ($entryChanges->contains(fn (LessonChange $change): bool => in_array($change->change_type->value, ['cancelled', 'moved'], true))) {
                    return null;
                }

                $subject = $schoolOrg->findSubject($entry->class_subject_id) ?? throw new ModelNotFoundException('Class subject not found.');
                $teacherId = $entry->teacher_id ?? $subject['teacher_id'];
                $roomId = $entry->room_id;

                foreach ($entryChanges as $change) {
                    if (! $change instanceof LessonChange) {
                        continue;
                    }

                    if ($change->change_type->value === 'substituted') {
                        $teacherId = $change->substitute_teacher_id;
                    }

                    if ($change->change_type->value === 'room_changed') {
                        $roomId = $change->room_id;
                    }
                }

                return [
                    'entryId' => $entry->id,
                    'subject' => $subject,
                    'period' => $entry->period,
                    'teacherId' => $teacherId,
                    'roomId' => $roomId,
                ];
            })
            ->filter();

        return $weeklyEntries
            ->concat($this->oneOffEntries(date: $date, schoolId: $this->string($attributes, 'school_id')))
            ->filter(function (array $effective) use ($candidatePeriod, $candidateTeacherId, $candidateStudents, $candidateRoomId): bool {
                /** @var array{id: string, school_id: string, class_id: ?string, group_id: ?string, teacher_id: ?string} $subject */
                $subject = $effective['subject'];
                /** @var Period $period */
                $period = $effective['period'];

                return $this->timesOverlap(
                    leftStartsAt: $candidatePeriod->starts_at,
                    leftEndsAt: $candidatePeriod->ends_at,
                    rightStartsAt: $period->starts_at,
                    rightEndsAt: $period->ends_at,
                ) && (
                    ($candidateTeacherId !== null && $candidateTeacherId === $effective['teacherId'])
                    || ($candidateRoomId !== null && $candidateRoomId === $effective['roomId'])
                    || array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject['id'])) !== []
                );
            })
            ->map(function (array $effective) use ($candidateTeacherId, $candidateStudents, $candidateRoomId): SlotOverlap {
                /** @var array{id: string, school_id: string, class_id: ?string, group_id: ?string, teacher_id: ?string} $subject */
                $subject = $effective['subject'];

                return new SlotOverlap(
                    entryId: $effective['entryId'],
                    teacher: $candidateTeacherId !== null && $candidateTeacherId === $effective['teacherId'],
                    students: array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject['id'])) !== [],
                    room: $candidateRoomId !== null && $candidateRoomId === $effective['roomId'],
                );
            })
            ->values();
    }

    /**
     * @return Collection<int, array{entryId: string, subject: array{id: string, school_id: string, class_id: ?string, group_id: ?string, teacher_id: ?string}, period: Period, teacherId: ?string, roomId: ?string}>
     */
    private function oneOffEntries(string $date, string $schoolId): Collection
    {
        $schoolOrg = app(SchoolClassGroupReadPort::class);
        $added = LessonChange::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'date', operator: '=', value: $date)
            ->where(column: 'change_type', operator: '=', value: 'added')
            ->whereNotNull('period_id')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (LessonChange $change) use ($schoolOrg): array {
                $subject = $schoolOrg->findSubject($change->class_subject_id) ?? throw new ModelNotFoundException('Class subject not found.');

                return [
                    'entryId' => $change->id,
                    'subject' => $subject,
                    'period' => Period::query()->findOrFail($change->period_id),
                    'teacherId' => $change->substitute_teacher_id ?? $subject['teacher_id'],
                    'roomId' => $change->room_id,
                ];
            });

        $moved = LessonChange::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'moved_to_date', operator: '=', value: $date)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(function (LessonChange $move) use ($schoolOrg): ?array {
                $entry = TimetableEntry::query()->with('period')->findOrFail($move->timetable_entry_id);
                $changes = LessonChange::query()
                    ->where(column: 'timetable_entry_id', operator: '=', value: $entry->id)
                    ->where(column: 'date', operator: '=', value: $move->date->toDateString())
                    ->orderBy('created_at')
                    ->orderBy('id')
                    ->get();

                if ($changes->contains(fn (LessonChange $change): bool => $change->change_type->value === 'cancelled')) {
                    return null;
                }

                $subject = $schoolOrg->findSubject($entry->class_subject_id) ?? throw new ModelNotFoundException('Class subject not found.');
                $teacherId = $entry->teacher_id ?? $subject['teacher_id'];
                $roomId = $entry->room_id;

                foreach ($changes as $change) {
                    if ($change->change_type->value === 'substituted') {
                        $teacherId = $change->substitute_teacher_id;
                    }

                    if ($change->change_type->value === 'room_changed') {
                        $roomId = $change->room_id;
                    }
                }

                $period = $move->period_id === null
                    ? ($entry->period ?? Period::query()->findOrFail($entry->period_id))
                    : Period::query()->findOrFail($move->period_id);

                return [
                    'entryId' => $move->id,
                    'subject' => $subject,
                    'period' => $period,
                    'teacherId' => $teacherId,
                    'roomId' => $roomId,
                ];
            })
            ->filter();

        return $added->concat($moved)->values();
    }

    private function datesOverlap(CarbonImmutable $leftStart, ?CarbonImmutable $leftEnd, CarbonImmutable $rightStart, ?CarbonImmutable $rightEnd): bool
    {
        return ($leftEnd === null || $rightStart->lte($leftEnd))
            && ($rightEnd === null || $leftStart->lte($rightEnd));
    }

    private function paritiesOverlap(string $left, string $right): bool
    {
        return $left === 'any' || $right === 'any' || $left === $right;
    }

    private function timesOverlap(string $leftStartsAt, string $leftEndsAt, string $rightStartsAt, string $rightEndsAt): bool
    {
        $leftStart = $this->clockMicros($leftStartsAt);
        $leftEnd = $this->clockMicros($leftEndsAt);
        $rightStart = $this->clockMicros($rightStartsAt);
        $rightEnd = $this->clockMicros($rightEndsAt);
        if ($leftStart === null || $leftEnd === null || $rightStart === null || $rightEnd === null) {
            return $leftStartsAt < $rightEndsAt && $rightStartsAt < $leftEndsAt;
        }

        return $leftStart < $rightEnd && $rightStart < $leftEnd;
    }

    /** PostgreSQL time keeps up to six fractional digits; comparisons retain the half-open interval. */
    private function clockMicros(string $time): ?int
    {
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?(?:\.(\d{1,6}))?$/', trim($time), $matches) !== 1) {
            return null;
        }
        $hours = (int) $matches[1];
        $minutes = (int) $matches[2];
        $seconds = (int) ($matches[3] ?? 0);
        $fraction = (int) str_pad($matches[4] ?? '', 6, '0');
        if ($hours > 24 || $minutes > 59 || $seconds > 59 || ($hours === 24 && ($minutes !== 0 || $seconds !== 0 || $fraction !== 0))) {
            return null;
        }

        return (($hours * 3600) + ($minutes * 60) + $seconds) * 1000000 + $fraction;
    }

    /** @param array<string, mixed> $attributes */
    private function string(array $attributes, string $key): string
    {
        $value = $attributes[$key] ?? null;

        if (! is_string($value)) {
            throw new \LogicException('Attribute ['.$key.'] must be a string.');
        }

        return $value;
    }

    /** @param array<string, mixed> $attributes */
    private function integer(array $attributes, string $key): int
    {
        $value = $attributes[$key] ?? null;

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new \LogicException('Attribute ['.$key.'] must be an integer.');
        }

        return (int) $value;
    }

    /** @param array<string, mixed> $attributes */
    private function nullableString(array $attributes, string $key): ?string
    {
        $value = $attributes[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @param array<string, mixed> $attributes */
    private function nullableDate(array $attributes, string $key): ?CarbonImmutable
    {
        $value = $attributes[$key] ?? null;

        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! $value instanceof \DateTimeInterface) {
            throw new \LogicException('Attribute ['.$key.'] must be a date.');
        }

        return CarbonImmutable::parse($value);
    }
}
