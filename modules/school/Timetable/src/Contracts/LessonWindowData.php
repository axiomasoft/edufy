<?php

declare(strict_types=1);

namespace Timetable\Contracts;

use DateTimeImmutable;

final readonly class LessonWindowData
{
    public function __construct(
        public ?string $classSubjectId,
        public string $date,
        public ?string $periodId,
        public ?string $classId,
        public ?string $groupId,
        public string $status,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
    ) {}
}
