<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class AssignmentData
{
    public function __construct(
        public string $id,
        public string $schoolId,
        public string $classSubjectId,
        public ?string $classId,
        public ?string $studyGroupId,
        public ?string $studentId,
        public ?string $termId,
    ) {}
}
