<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Application\Support\TypedArray;
use Contingent\Domain\Models\StudentEnrollment;
use SchoolOrg\Contracts\ActiveStudentRoster;

final class ActiveStudentRosterEloquentReader implements ActiveStudentRoster
{
    /** @return list<string> */
    public function forClass(string $classId): array
    {
        return TypedArray::stringList(
            StudentEnrollment::query()
                ->where(column: 'class_id', operator: '=', value: $classId)
                ->where(column: 'is_active', operator: '=', value: true)
                ->orderBy(column: 'student_id')
                ->pluck(column: 'student_id')
        );
    }

    /**
     * @param  list<string>  $studentIds
     * @return list<string>
     */
    public function among(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return TypedArray::stringList(
            StudentEnrollment::query()
                ->whereIn(column: 'student_id', values: $studentIds)
                ->where(column: 'is_active', operator: '=', value: true)
                ->orderBy(column: 'student_id')
                ->pluck(column: 'student_id')
        );
    }
}
