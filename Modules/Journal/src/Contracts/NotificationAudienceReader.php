<?php

declare(strict_types=1);

namespace Journal\Contracts;

use DateTimeImmutable;

interface NotificationAudienceReader
{
    public function parentVisibilityDueAt(string $visibility, string $entityId): ?DateTimeImmutable;

    /** @return list<string> */
    public function studentsForLesson(string $sessionId): array;

    /** @return list<string> */
    public function studentsForAssignment(string $assignmentId): array;
}
