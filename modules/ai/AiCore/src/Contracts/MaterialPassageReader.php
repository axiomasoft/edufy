<?php

declare(strict_types=1);

namespace AiCore\Contracts;

interface MaterialPassageReader
{
    public function read(string $learnerId, string $classId, string $topicId, string $entryId,
        int $sectionIndex, int $requestedRevision): MaterialPassageRead;
}
