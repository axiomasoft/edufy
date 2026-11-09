<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** School enrollment on a date in the explicit school of the gate context. */
interface JournalStudentReader
{
    public function enrolled(string $studentId, string $date, string $schoolId, ?string $classId = null): bool;
}
