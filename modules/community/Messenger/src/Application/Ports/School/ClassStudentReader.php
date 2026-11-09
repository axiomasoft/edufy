<?php

declare(strict_types=1);

namespace Messenger\Application\Ports\School;

/** Current class roster from School, used with Identity's current parent relationships. */
interface ClassStudentReader
{
    /** @return list<string> Complete bounded roster; unavailable/incomplete is not an empty class. */
    public function studentIds(string $classId, string $schoolId): array;
}
