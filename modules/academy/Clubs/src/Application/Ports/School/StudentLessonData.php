<?php

declare(strict_types=1);

namespace Clubs\Application\Ports\School;

use DateTimeImmutable;

/** Local consumer copy of Journal/Contracts/StudentLessonData (owner: school); disposition pending:C1.1 (A2.5). */
final readonly class StudentLessonData
{
    public function __construct(
        public string $classSubjectId,
        public ?string $sessionId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
    ) {}
}
