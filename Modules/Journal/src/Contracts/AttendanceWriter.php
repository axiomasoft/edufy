<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface AttendanceWriter
{
    /** @param list<AttendanceInput> $marks */
    public function mark(string $sessionId, array $marks, string $actorId): int;

    public function declare(AbsenceInput $input, string $actorId): string;

    public function apply(string $episodeId, string $actorId, bool $confirm = false): int;

    public function revert(string $episodeId, string $actorId, ?string $endsOn = null, string $status = 'cancelled'): int;
}
