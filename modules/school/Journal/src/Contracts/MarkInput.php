<?php

declare(strict_types=1);

namespace Journal\Contracts;

final readonly class MarkInput
{
    public function __construct(
        public string $studentId,
        public string $classSubjectId,
        public string $kind,
        public string $value,
        public string $scaleId,
        public ?string $classSessionId = null,
        public ?string $termId = null,
        public ?string $categoryId = null,
        public string $weight = '1.00',
        public ?string $comment = null,
        public ?string $assignmentId = null,
        public ?string $submissionId = null,
    ) {}
}
