<?php

declare(strict_types=1);

namespace Journal\Application\Ports\Ai;

/** Local consumer copy of AiCore/Contracts/DictatedBehaviorNotePort (owner: ai); disposition pending:C4.2 (A2.5). */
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
