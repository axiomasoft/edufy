<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

final readonly class ResolvedSubjectScope
{
    public function __construct(
        public string $schoolId,
        public ?string $studentId,
        public ?string $subjectType,
        public ?string $subjectId,
    ) {}
}
