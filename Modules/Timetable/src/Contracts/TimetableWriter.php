<?php

declare(strict_types=1);

namespace Timetable\Contracts;

use DateTimeInterface;
use Timetable\Domain\Models\LessonChange;
use Timetable\Domain\Models\TimetableEntry;

interface TimetableWriter
{
    /** @param array<string, mixed> $attributes */
    public function createEntry(array $attributes): TimetableEntry;

    /** @param array<string, mixed> $attributes */
    public function updateEntry(TimetableEntry $entry, array $attributes): TimetableEntry;

    /** @param array<string, mixed> $attributes */
    public function createLessonChange(array $attributes): LessonChange;

    public function cloneForSubstitution(
        TimetableEntry $entry,
        string $teacherId,
        string $reason,
        DateTimeInterface $validFrom,
        ?DateTimeInterface $validTo,
    ): TimetableEntry;
}
