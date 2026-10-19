<?php

declare(strict_types=1);

namespace Timetable\Domain\Invariants;

final readonly class SlotOverlap
{
    public function __construct(
        public string $entryId,
        public bool $teacher,
        public bool $students,
        public bool $room,
    ) {}
}
