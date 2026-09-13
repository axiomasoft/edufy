<?php

declare(strict_types=1);

namespace Timetable\Application;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Validation\ValidationException;
use Platform\Contracts\SettingsPort;
use SchoolOrg\Domain\Models\ClassSubject;
use SchoolOrg\Domain\Models\School;
use Timetable\Contracts\TimetableWriter as TimetableWriterContract;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

final readonly class TimetableWriter implements TimetableWriterContract
{
    public function __construct(
        private SettingsPort $settings,
    ) {}

    public function createEntry(array $attributes): TimetableEntry
    {
        $this->rejectRetroactiveEntry(attributes: $attributes);

        return TimetableEntry::query()->create(attributes: $attributes);
    }

    public function updateEntry(TimetableEntry $entry, array $attributes): TimetableEntry
    {
        if (array_key_exists('valid_from', $attributes)) {
            $candidate = array_replace($entry->getAttributes(), $attributes);
            $this->rejectRetroactiveEntry(attributes: $candidate);
        }

        $entry->fill($attributes);
        $entry->save();

        return $entry;
    }

    public function createLessonChange(array $attributes): LessonChange
    {
        return LessonChange::query()->create(attributes: $attributes);
    }

    public function cloneForSubstitution(
        TimetableEntry $entry,
        string $teacherId,
        string $reason,
        DateTimeInterface $validFrom,
        ?DateTimeInterface $validTo,
    ): TimetableEntry {
        $schoolId = $this->stringAttribute(attributes: $entry->getAttributes(), key: 'school_id');
        $threshold = $this->settings->resolve(key: 'sch.absence_short_term_threshold_days', scopeIds: ['school' => $schoolId]);
        $days = CarbonImmutable::instance($validFrom)
            ->startOfDay()
            ->diffInDays(CarbonImmutable::instance($validTo ?? $validFrom)->startOfDay()) + 1;

        if (! is_int($threshold) || $days < $threshold) {
            throw ValidationException::withMessages([
                'valid_to' => 'Короткая замена оформляется точечным изменением урока, а не клоном сетки.',
            ]);
        }

        $substitutedTeacherId = $entry->teacher_id ?? ClassSubject::query()
            ->whereKey($entry->class_subject_id)
            ->value('teacher_id');

        if (! is_string($substitutedTeacherId) || $substitutedTeacherId === '') {
            throw ValidationException::withMessages([
                'teacher_id' => 'Для временной замены нужен замещаемый учитель.',
            ]);
        }

        $this->updateEntry(entry: $entry, attributes: [
            'valid_to' => CarbonImmutable::instance($validFrom)->toDateString(),
        ]);

        $attributes = $entry->getAttributes();
        unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
        $attributes['teacher_id'] = $teacherId;
        $attributes['substitution_for_teacher_id'] = $substitutedTeacherId;
        $attributes['substitution_reason'] = $reason;
        $attributes['valid_from'] = CarbonImmutable::instance($validFrom)->toDateString();
        $attributes['valid_to'] = $validTo === null ? null : CarbonImmutable::instance($validTo)->toDateString();

        return $this->createEntry(attributes: $attributes);
    }

    /** @param array<string, mixed> $attributes */
    private function rejectRetroactiveEntry(array $attributes): void
    {
        $schoolId = $this->stringAttribute(attributes: $attributes, key: 'school_id');
        $validFrom = $this->stringAttribute(attributes: $attributes, key: 'valid_from');
        $school = School::query()->findOrFail($schoolId);
        $schoolToday = now($school->timezone)->startOfDay();
        $effectiveDate = CarbonImmutable::parse($validFrom, $school->timezone)->startOfDay();

        if ($effectiveDate->lt($schoolToday)) {
            throw ValidationException::withMessages([
                'valid_from' => 'Изменение сетки задним числом запрещено.',
            ]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function stringAttribute(array $attributes, string $key): string
    {
        $value = $attributes[$key] ?? null;

        if (! is_string($value) || $value === '') {
            throw ValidationException::withMessages([$key => 'Поле обязательно.']);
        }

        return $value;
    }
}
