<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

use DateTimeImmutable;
use LogicException;

/** Local consumer copy of Journal/Contracts/StudentLessonReadResult (owner: school); delegated locally inside cell school. */
final readonly class StudentLessonReadResult
{
    /** @param list<StudentLessonData> $lessons */
    public function __construct(
        public string $studentId,
        public string $schoolId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
        public StudentLessonReadState $state,
        public array $lessons,
        public ?string $reason,
    ) {
        if ($startsAt >= $endsAt || ($state === StudentLessonReadState::Complete && $reason !== null)
            || ($state !== StudentLessonReadState::Complete && ($reason === null || $lessons !== []))) {
            throw new LogicException('Недопустимый результат чтения уроков ученика.');
        }
    }
}
