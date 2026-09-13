<?php

declare(strict_types=1);

namespace Timetable\Domain\Invariants;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use SchoolOrg\Contracts\ClassSubjectStudentReader;
use SchoolOrg\Domain\Models\ClassSubject;
use Timetable\Domain\Models\Period;
use Timetable\Domain\Models\TimetableEntry;

final readonly class SlotOverlapPredicate
{
    public function __construct(private ClassSubjectStudentReader $students) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @return Collection<int, SlotOverlap>
     */
    public function detect(array $attributes, ?string $ignoreEntryId = null): Collection
    {
        $candidatePeriod = Period::query()->findOrFail($this->string($attributes, 'period_id'));
        $candidateSubject = ClassSubject::query()->findOrFail($this->string($attributes, 'class_subject_id'));
        $candidateTeacherId = $this->nullableString($attributes, 'teacher_id') ?? $candidateSubject->teacher_id;
        $candidateStudents = $this->students->studentIds(classSubjectId: $candidateSubject->id);
        $candidateStart = CarbonImmutable::parse($this->string($attributes, 'valid_from'));
        $candidateEnd = $this->nullableDate($attributes, 'valid_to');

        return TimetableEntry::query()
            ->where(column: 'school_id', operator: '=', value: $this->string($attributes, 'school_id'))
            ->where(column: 'weekday', operator: '=', value: (int) $attributes['weekday'])
            ->when($ignoreEntryId !== null, fn ($query) => $query->whereKeyNot($ignoreEntryId))
            ->with('period')
            ->get()
            ->filter(function (TimetableEntry $entry) use ($attributes, $candidatePeriod, $candidateTeacherId, $candidateStudents, $candidateStart, $candidateEnd): bool {
                if (! $this->datesOverlap(
                    leftStart: $candidateStart,
                    leftEnd: $candidateEnd,
                    rightStart: $entry->valid_from,
                    rightEnd: $entry->valid_to,
                ) || ! $this->paritiesOverlap(left: (string) $attributes['week_parity'], right: $entry->week_parity->value)) {
                    return false;
                }

                $period = $entry->period;

                if (! $this->timesOverlap(
                    leftStartsAt: $candidatePeriod->starts_at,
                    leftEndsAt: $candidatePeriod->ends_at,
                    rightStartsAt: $period->starts_at,
                    rightEndsAt: $period->ends_at,
                )) {
                    return false;
                }

                $subject = ClassSubject::query()->findOrFail($entry->class_subject_id);
                $teacherId = $entry->teacher_id ?? $subject->teacher_id;
                $teacherConflict = $candidateTeacherId !== null && $candidateTeacherId === $teacherId;
                $roomId = $this->nullableString($attributes, 'room_id');
                $roomConflict = $roomId !== null && $roomId === $entry->room_id;
                $studentConflict = array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject->id)) !== [];

                return $teacherConflict || $roomConflict || $studentConflict;
            })
            ->map(function (TimetableEntry $entry) use ($attributes, $candidateTeacherId, $candidateStudents): SlotOverlap {
                $subject = ClassSubject::query()->findOrFail($entry->class_subject_id);
                $roomId = $this->nullableString($attributes, 'room_id');

                return new SlotOverlap(
                    entryId: $entry->id,
                    teacher: $candidateTeacherId !== null && $candidateTeacherId === ($entry->teacher_id ?? $subject->teacher_id),
                    students: array_intersect($candidateStudents, $this->students->studentIds(classSubjectId: $subject->id)) !== [],
                    room: $roomId !== null && $roomId === $entry->room_id,
                );
            })
            ->values();
    }

    private function datesOverlap(CarbonImmutable $leftStart, ?CarbonImmutable $leftEnd, CarbonImmutable $rightStart, ?CarbonImmutable $rightEnd): bool
    {
        return ($leftEnd === null || $rightStart->lt($leftEnd))
            && ($rightEnd === null || $leftStart->lt($rightEnd));
    }

    private function paritiesOverlap(string $left, string $right): bool
    {
        return $left === 'any' || $right === 'any' || $left === $right;
    }

    private function timesOverlap(string $leftStartsAt, string $leftEndsAt, string $rightStartsAt, string $rightEndsAt): bool
    {
        return $leftStartsAt < $rightEndsAt && $rightStartsAt < $leftEndsAt;
    }

    /** @param array<string, mixed> $attributes */
    private function string(array $attributes, string $key): string
    {
        return (string) $attributes[$key];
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

        return $value === null ? null : CarbonImmutable::parse((string) $value);
    }
}
