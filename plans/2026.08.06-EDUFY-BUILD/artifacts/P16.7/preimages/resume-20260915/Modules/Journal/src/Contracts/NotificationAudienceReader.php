<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface NotificationAudienceReader
{
    /** @return list<string> */
    public function studentsForLesson(string $sessionId): array;

    /** @return list<string> */
    public function studentsForAssignment(string $assignmentId): array;
}
