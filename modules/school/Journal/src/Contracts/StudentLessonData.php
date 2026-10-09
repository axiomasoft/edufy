<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

final readonly class StudentLessonData
{
    public function __construct(
        public string $classSubjectId,
        public ?string $sessionId,
        public DateTimeImmutable $startsAt,
        public DateTimeImmutable $endsAt,
    ) {}
}
