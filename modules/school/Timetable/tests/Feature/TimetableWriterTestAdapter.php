<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Queue;
use Timetable\Contracts\LessonChangeInput;
use Timetable\Contracts\SubstitutionInput;
use Timetable\Contracts\TimetableEntryInput;
use Timetable\Contracts\TimetableWriter;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

final readonly class TimetableWriterTestAdapter
{
    public function __construct(private TimetableWriter $writer) {}

    /** @param array<string, mixed> $attributes */
    public function createEntry(array $attributes): TimetableEntry
    {
        return TimetableEntry::query()->findOrFail($this->writer->createEntry(new TimetableEntryInput($attributes)));
    }

    /** @param array<string, mixed> $attributes */
    public function updateEntry(TimetableEntry $entry, array $attributes): TimetableEntry
    {
        return TimetableEntry::query()->findOrFail($this->writer->updateEntry($entry->id, new TimetableEntryInput($attributes)));
    }

    /** @param array<string, mixed> $attributes */
    public function createLessonChange(array $attributes): LessonChange
    {
        return LessonChange::query()->findOrFail($this->writer->createLessonChange(new LessonChangeInput($attributes)));
    }

    public function cloneForSubstitution(TimetableEntry $entry, string $teacherId, string $reason, DateTimeInterface $validFrom, ?DateTimeInterface $validTo): TimetableEntry
    {
        return TimetableEntry::query()->findOrFail($this->writer->cloneForSubstitution($entry->id, new SubstitutionInput(
            teacherId: $teacherId,
            reason: $reason,
            validFrom: $validFrom,
            validTo: $validTo,
        )));
    }
}

function timetableWriter(): TimetableWriterTestAdapter
{
    Queue::fake();

    return new TimetableWriterTestAdapter(app(TimetableWriter::class));
}
