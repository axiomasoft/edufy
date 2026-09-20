<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Application\Support\TypedArray;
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

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function enrolledAmong(array $studentIds, string $date, ?string $classId = null): array
    {
        $ids = [];
        foreach (array_chunk(array_values(array_unique($studentIds)), 200) as $batch) {
            $query = $classId === null ? SchoolEnrollment::query() : StudentEnrollment::query()->where('class_id', $classId);
            $query->whereIn('student_id', $batch)->where('enrolled_at', '<=', $date);
            $ids = [...$ids, ...TypedArray::stringList((clone $query)->whereNull('left_at')->pluck('student_id')), ...TypedArray::stringList((clone $query)->where('left_at', '>', $date)->pluck('student_id'))];
        }

        return TypedArray::uniqueSortedStrings($ids);
    }

    public function classIdsOverlapping(string $studentId, string $startsOn, string $endsOn): array
    {
        $enrollments = StudentEnrollment::query()
            ->where(column: 'student_id', operator: '=', value: $studentId)
            ->where(column: 'enrolled_at', operator: '<=', value: $endsOn);

        $classIds = [
            ...TypedArray::stringList((clone $enrollments)->whereNull('left_at')->pluck('class_id')),
            ...TypedArray::stringList((clone $enrollments)->where(column: 'left_at', operator: '>', value: $startsOn)->pluck('class_id')),
        ];

        return TypedArray::uniqueSortedStrings($classIds);
    }
}
