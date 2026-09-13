<?php

declare(strict_types=1);

namespace Contingent\Contracts;

interface JournalStudentReader
{
    public function enrolled(string $studentId, string $date, ?string $classId = null): bool;
}
