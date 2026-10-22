<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

use DateTimeImmutable;

/** Local consumer copy of Journal/Contracts/StudentLessonData (owner: school); delegated locally inside cell school. */
final readonly class StudentLessonData
{
    public function __construct(
        public string $classSubjectId,
        public ?string $sessionId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
    ) {}
}
