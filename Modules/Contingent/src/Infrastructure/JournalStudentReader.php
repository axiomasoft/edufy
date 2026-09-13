<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Contracts\JournalStudentReader as Reader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;

final readonly class JournalStudentReader implements Reader
{
    public function enrolled(string $studentId, string $date, ?string $classId = null): bool
    {
        $query = $classId === null ? SchoolEnrollment::query() : StudentEnrollment::query()->where(column: 'class_id', operator: '=', value: $classId);

        $query->where(column: 'student_id', operator: '=', value: $studentId)->where(column: 'enrolled_at', operator: '<=', value: $date);

        return (clone $query)->whereNull('left_at')->exists()
            || (clone $query)->where(column: 'left_at', operator: '>', value: $date)->exists();
    }
}
