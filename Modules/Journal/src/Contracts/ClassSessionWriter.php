<?php

declare(strict_types=1);

namespace Journal\Contracts;

interface ClassSessionWriter
{
    /** @param list<PlannedSession> $candidates */
    public function synchronize(string $schoolId, string $date, array $candidates): SessionWriteResult;
}
