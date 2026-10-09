<?php

declare(strict_types=1);

namespace Notifications\Application\Ports\School;

use DateTimeImmutable;

/** Local consumer copy of Journal/Contracts/NotificationAudienceReader (owner: school); disposition pending:C1.1 (A2.4). */
interface NotificationAudienceReader
{
    public function parentVisibilityDueAt(string $visibility, string $entityId): ?DateTimeImmutable;

    /** @return list<string> */
    public function studentsForLesson(string $sessionId): array;

    /** @return list<string> */
    public function studentsForAssignment(string $assignmentId): array;
}
