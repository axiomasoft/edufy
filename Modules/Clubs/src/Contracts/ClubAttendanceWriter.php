<?php

declare(strict_types=1);

namespace Clubs\Contracts;

interface ClubAttendanceWriter
{
    public function mark(string $sessionId, string $studentId, string $status, string $actorId, ?string $comment = null): string;
}
