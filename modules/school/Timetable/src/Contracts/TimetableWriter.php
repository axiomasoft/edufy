<?php

declare(strict_types=1);

namespace Timetable\Contracts;

interface TimetableWriter
{
    public function createEntry(TimetableEntryInput $input): string;

    public function updateEntry(string $entryId, TimetableEntryInput $input): string;

    public function createLessonChange(LessonChangeInput $input): string;

    public function cloneForSubstitution(string $entryId, SubstitutionInput $input): string;
}
