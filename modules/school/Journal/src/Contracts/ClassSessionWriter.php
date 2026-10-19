<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface ClassSessionWriter
{
    /** @param list<PlannedSession> $candidates */
    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult;

    public function conduct(string $sessionId, string $actorId, string $topic, ?string $notes = null): void;

    public function amend(string $sessionId, string $actorId, string $topic, ?string $notes = null): void;

    public function cancel(string $sessionId, string $actorId, string $reason): void;
}
