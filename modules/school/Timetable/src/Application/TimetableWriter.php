<?php

declare(strict_types=1);

namespace Timetable\Application;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Support\ModelSnapshot;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use SchoolOrg\Contracts\SchoolClassGroupReadPort;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Contracts\LessonChangeInput;
use Timetable\Contracts\SubstitutionInput;
use Timetable\Contracts\TimetableEntryInput;
use Timetable\Contracts\TimetableWriter as TimetableWriterContract;
use Timetable\Domain\Invariants\SlotOverlap;
use Timetable\Domain\Invariants\SlotOverlapPredicate;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

final readonly class TimetableWriter implements TimetableWriterContract
{
    public function __construct(
        private SettingsPort $settings,
        private SlotOverlapPredicate $overlaps,
    ) {}

    public function createEntry(TimetableEntryInput $input): string
    {
        return DB::transaction(function () use ($input): string {
            $attributes = $input->attributes;
            $this->lockSchool(attributes: $attributes);
            $this->rejectRetroactiveEntry(attributes: $attributes);
            $this->rejectOverlaps(attributes: $attributes);

            return ModelSnapshot::scalarKeyString(model: TimetableEntry::query()->create(attributes: $attributes));
        });
    }

    public function updateEntry(string $entryId, TimetableEntryInput $input): string
    {
        return DB::transaction(function () use ($entryId, $input): string {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entryId);
            $attributes = $input->attributes;
            $candidate = array_replace($entry->getAttributes(), $attributes);
            $this->lockSchool(attributes: $candidate);
            $this->rejectRetroactiveEntry(attributes: $candidate);
            $this->rejectOverlaps(attributes: $candidate, ignoreEntryIds: [$entry->id]);

            $entry->fill($attributes);
            $entry->save();

            return ModelSnapshot::scalarKeyString(model: $entry);
        });
    }

    public function createLessonChange(LessonChangeInput $input): string
    {
        return DB::transaction(function () use ($input): string {
            $attributes = $input->attributes;
            $this->lockSchool(attributes: $attributes);
            $this->rejectLessonChangeOverlap(attributes: $attributes);

            return ModelSnapshot::scalarKeyString(model: LessonChange::query()->create(attributes: $attributes));
        });
    }

    public function cloneForSubstitution(string $entryId, SubstitutionInput $input): string
    {
        return DB::transaction(function () use ($entryId, $input): string {
            $entry = TimetableEntry::query()->lockForUpdate()->findOrFail($entryId);
            $schoolId = $this->stringAttribute(attributes: $entry->getAttributes(), key: 'school_id');
            $replacementFrom = CarbonImmutable::instance($input->validFrom)->startOfDay();
            $threshold = ModelSnapshot::intFromScalar($this->settings->resolve(key: 'sch.absence_short_term_threshold_days', scopeIds: ['school' => $schoolId]));
            $days = $replacementFrom->diffInDays(CarbonImmutable::instance($input->validTo ?? $input->validFrom)->startOfDay()) + 1;

            if ($days < $threshold) {
                throw ValidationException::withMessages([
                    'valid_to' => 'Короткая замена оформляется точечным изменением урока, а не клоном сетки.',
                ]);
            }

            if ($replacementFrom->lte($entry->valid_from)) {
                throw ValidationException::withMessages([
                    'valid_from' => 'Длительная замена должна начинаться после начала исходной сетки.',
                ]);
            }

            $substitutedTeacherId = $entry->teacher_id ?? (app(SchoolClassGroupReadPort::class)->findSubject($entry->class_subject_id)['teacher_id'] ?? null);

            if (! is_string($substitutedTeacherId) || $substitutedTeacherId === '') {
                throw ValidationException::withMessages([
                    'teacher_id' => 'Для временной замены нужен замещаемый учитель.',
                ]);
            }

            $attributes = $entry->getAttributes();
            unset($attributes['id'], $attributes['created_at'], $attributes['updated_at']);
            $attributes['teacher_id'] = $input->teacherId;
            $attributes['substitution_for_teacher_id'] = $substitutedTeacherId;
            $attributes['substitution_reason'] = $input->reason;
            $attributes['valid_from'] = $replacementFrom->toDateString();
            $attributes['valid_to'] = $input->validTo === null ? null : CarbonImmutable::instance($input->validTo)->toDateString();

            $this->lockSchool(attributes: $attributes);
            $this->rejectRetroactiveEntry(attributes: $attributes);

            $entry->update(['valid_to' => $replacementFrom->subDay()->toDateString()]);
            $this->rejectOverlaps(attributes: $attributes, ignoreEntryIds: [$entry->id]);

            return ModelSnapshot::scalarKeyString(model: TimetableEntry::query()->create(attributes: $attributes));
        });
    }

    /** @param array<string, mixed> $attributes */
    private function rejectRetroactiveEntry(array $attributes): void
    {
        $schoolId = $this->stringAttribute(attributes: $attributes, key: 'school_id');
        $validFrom = $this->stringAttribute(attributes: $attributes, key: 'valid_from');
        $timezone = app(SchoolClassGroupReadPort::class)->schoolTimezone($schoolId);
        $schoolToday = now($timezone)->startOfDay();
        $effectiveDate = CarbonImmutable::parse($validFrom, $timezone)->startOfDay();

        if ($effectiveDate->lt($schoolToday)) {
            throw ValidationException::withMessages([
                'valid_from' => 'Изменение сетки задним числом запрещено.',
            ]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function lockSchool(array $attributes): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ["timetable:{$this->stringAttribute(attributes: $attributes, key: 'school_id')}"]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ignoreEntryIds
     */
    private function rejectOverlaps(array $attributes, array $ignoreEntryIds = []): void
    {
        $overlaps = $this->overlaps->detect(attributes: $attributes, ignoreEntryIds: $ignoreEntryIds);

        if ($overlaps->isEmpty()) {
            return;
        }

        $blocking = $overlaps->filter(fn (SlotOverlap $overlap): bool => $overlap->teacher || $overlap->students);

        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages([
                'slot' => 'Учитель или ученики уже заняты в пересекающемся временном слоте.',
            ]);
        }

        $mode = $this->settings->resolve(
            key: 'sch.room_overlap_check_mode',
            scopeIds: ['school' => $this->stringAttribute(attributes: $attributes, key: 'school_id')],
        );

        if ($mode === 'enforce') {
            throw ValidationException::withMessages([
                'room_id' => 'Кабинет уже занят в пересекающемся временном слоте.',
            ]);
        }

        if ($mode === 'warn') {
            Log::warning('Пересечение расписания по кабинету.', [
                'school_id' => $this->stringAttribute(attributes: $attributes, key: 'school_id'),
                'conflicting_entry_ids' => $overlaps->pluck('entryId')->all(),
            ]);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function rejectLessonChangeOverlap(array $attributes): void
    {
        $type = $this->stringAttribute(attributes: $attributes, key: 'change_type');

        if ($type === 'cancelled') {
            return;
        }

        $entryId = $attributes['timetable_entry_id'] ?? null;
        $entry = is_string($entryId) && $entryId !== ''
            ? TimetableEntry::query()->findOrFail($entryId)
            : null;
        $subjectId = $entry === null
            ? $this->stringAttribute(attributes: $attributes, key: 'class_subject_id')
            : $entry->class_subject_id;
        $subject = app(SchoolClassGroupReadPort::class)->findSubject($subjectId) ?? throw new ModelNotFoundException('Class subject not found.');
        $date = $type === 'moved'
            ? $this->stringAttribute(attributes: $attributes, key: 'moved_to_date')
            : $this->stringAttribute(attributes: $attributes, key: 'date');
        $day = CarbonImmutable::parse($date);

        $periodId = $attributes['period_id'] ?? $entry?->period_id;

        if ($periodId === null) {
            return;
        }

        $ignoredEntryIds = LessonChange::query()
            ->where(column: 'school_id', operator: '=', value: $this->stringAttribute(attributes: $attributes, key: 'school_id'))
            ->where(column: 'date', operator: '=', value: $this->stringAttribute(attributes: $attributes, key: 'date'))
            ->whereIn(column: 'change_type', values: ['cancelled', 'moved'])
            ->whereNotNull('timetable_entry_id')
            ->pluck('timetable_entry_id')
            ->all();

        if ($entry !== null) {
            $ignoredEntryIds[] = $entry->id;
        }

        $this->rejectEffectiveDayOverlaps(attributes: [
            'school_id' => $this->stringAttribute(attributes: $attributes, key: 'school_id'),
            'class_subject_id' => $subjectId,
            'weekday' => $day->dayOfWeekIso,
            'period_id' => $periodId,
            'room_id' => $attributes['room_id'] ?? $entry?->room_id,
            'teacher_id' => $attributes['substitute_teacher_id'] ?? ($entry === null ? null : $entry->teacher_id) ?? $subject['teacher_id'],
            'week_parity' => 'any',
            'valid_from' => $day->toDateString(),
            'valid_to' => $day->toDateString(),
        ], ignoreEntryIds: ModelSnapshot::stringList($ignoredEntryIds));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $ignoreEntryIds
     */
    private function rejectEffectiveDayOverlaps(array $attributes, array $ignoreEntryIds = []): void
    {
        $overlaps = $this->overlaps->detectOnDate(attributes: $attributes, ignoreEntryIds: $ignoreEntryIds);

        if ($overlaps->isEmpty()) {
            return;
        }

        $blocking = $overlaps->filter(fn (SlotOverlap $overlap): bool => $overlap->teacher || $overlap->students);

        if ($blocking->isNotEmpty()) {
            throw ValidationException::withMessages([
                'slot' => 'Учитель или ученики уже заняты в пересекающемся временном слоте.',
            ]);
        }

        $mode = $this->settings->resolve(
            key: 'sch.room_overlap_check_mode',
            scopeIds: ['school' => $this->stringAttribute(attributes: $attributes, key: 'school_id')],
        );

        if ($mode === 'enforce') {
            throw ValidationException::withMessages([
                'room_id' => 'Кабинет уже занят в пересекающемся временном слоте.',
            ]);
        }

        if ($mode === 'warn') {
            Log::warning('Пересечение расписания по кабинету.', [
                'school_id' => $this->stringAttribute(attributes: $attributes, key: 'school_id'),
                'conflicting_entry_ids' => $overlaps->pluck('entryId')->all(),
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
