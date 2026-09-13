<?php

declare(strict_types=1);

namespace Contingent\Infrastructure;

use Contingent\Domain\Models\StudentEnrollment;
use SchoolOrg\Contracts\ActiveStudentRoster;

final class ActiveStudentRosterEloquentReader implements ActiveStudentRoster
{
    public function forClass(string $classId): array
    {
        return StudentEnrollment::query()
            ->where(column: 'class_id', operator: '=', value: $classId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->orderBy(column: 'student_id')
            ->pluck(column: 'student_id')
            ->all();
    }

    public function among(array $studentIds): array
    {
        if ($studentIds === []) {
            return [];
        }

        return StudentEnrollment::query()
            ->whereIn(column: 'student_id', values: $studentIds)
            ->where(column: 'is_active', operator: '=', value: true)
            ->orderBy(column: 'student_id')
            ->pluck(column: 'student_id')
            ->all();
    }
}
