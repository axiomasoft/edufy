<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface DictatedBehaviorNotePort
{
    public function insert(
        string $schoolId,
        string $studentId,
        string $authorId,
        string $kind,
        string $text,
        string $aiTaskId,
    ): string;
}
