<?php

declare(strict_types=1);

namespace AiCore\Contracts;

/** Prepared content correlation, not a permission or a stored consent grant. */
final readonly class PreparedKnowledgeRun
{
    public function __construct(
        public string $studentId,
        public string $disciplineId,
        public KnowledgeRunDelta $delta,
        public ?string $kbTopicId,
        public ?string $schoolId,
    ) {}
}
