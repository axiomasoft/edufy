<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Application\Support\TypedArray;
use Contingent\Contracts\SchoolStudentReader;
use Contingent\Domain\Models\SchoolEnrollment;
use Contingent\Domain\Models\StudentEnrollment;
use DateTimeImmutable;

final readonly class SchoolStudentEloquentReader implements SchoolStudentReader
{
    /** @return list<string> */
    public function activeStudentIds(string $schoolId, DateTimeImmutable $date): array
    {
        $day = $date->format('Y-m-d');

        $classStudents = [
            ...TypedArray::stringList(StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereNull(columns: 'left_at')
                ->pluck(column: 'student_id')),
            ...TypedArray::stringList(StudentEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->where(column: 'left_at', operator: '>', value: $day)
                ->pluck(column: 'student_id')),
        ];

        $schoolStudents = [
            ...TypedArray::stringList(SchoolEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereIn(column: 'status', values: ['active', 'academic_leave'])
                ->whereNull(columns: 'left_at')
                ->pluck(column: 'student_id')),
            ...TypedArray::stringList(SchoolEnrollment::query()
                ->where(column: 'school_id', operator: '=', value: $schoolId)
                ->where(column: 'enrolled_at', operator: '<=', value: $day)
                ->whereIn(column: 'status', values: ['active', 'academic_leave'])
                ->where(column: 'left_at', operator: '>', value: $day)
                ->pluck(column: 'student_id')),
        ];

        return TypedArray::uniqueSortedStrings([...$classStudents, ...$schoolStudents]);
    }
}
