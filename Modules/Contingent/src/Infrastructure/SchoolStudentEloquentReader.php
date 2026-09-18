<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Contracts\SchoolStudentReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;

final readonly class SchoolStudentEloquentReader implements SchoolStudentReader
{
    public function activeStudentIds(string $schoolId, DateTimeImmutable $date): array
    {
        $day = $date->format('Y-m-d');

        $classStudents = [
            ...StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereNull(columns: 'left_at')
                ->pluck(column: 'student_id')
                ->all(),
            ...StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->where(column: 'left_at', operator: '>', value: $day)
                ->pluck(column: 'student_id')
                ->all(),
        ];

        $schoolStudents = [
            ...SchoolEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereIn(column: 'status', values: ['active', 'academic_leave'])
                ->whereNull(columns: 'left_at')
                ->pluck(column: 'student_id')
                ->all(),
            ...SchoolEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereIn(column: 'status', values: ['active', 'academic_leave'])
                ->where(column: 'left_at', operator: '>', value: $day)
                ->pluck(column: 'student_id')
                ->all(),
        ];

        $ids = array_values(array_unique([...$classStudents, ...$schoolStudents]));
        sort($ids);

        return $ids;
    }
}
