<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeInterface;

final readonly class AssignmentInput
{
    public function __construct(
        public string $classSubjectId,
        public string $source,
        public string $description,
        public ?string $classId = null,
        public ?string $studyGroupId = null,
        public ?string $studentId = null,
        public ?string $disciplineId = null,
        public ?DateTimeInterface $dueAt = null,
    ) {}
}
