<?php

declare(strict_types=1);

namespace Timetable\Contracts;

interface ClassSessionWriter
{
    /** @param list<SessionCandidate> $candidates */
    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult;
}
