<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface KnowledgeProfile
{
    public function applyRunResult(string $studentId, string $disciplineId, KnowledgeRunDelta $delta): KnowledgeMapEntryData;
}
