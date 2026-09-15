<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure;

use SchoolOrg\Contracts\SchoolClassReader;
use SchoolOrg\Domain\Models\AcademicYear;
use SchoolOrg\Domain\Models\SchoolClass;

final class SchoolClassEloquentReader implements SchoolClassReader
{
    public function get(string $classId): ?array
    {
        return SchoolClass::query()->find($classId)?->getAttributes();
    }

    public function nextAcademicYearId(string $academicYearId): ?string
    {
        $year = AcademicYear::query()->find($academicYearId);
        if ($year === null) {
            return null;
        }
        $next = AcademicYear::query()->where('school_id', $year->school_id)
            ->whereYear('starts_on', $year->starts_on->year + 1)
            ->where('starts_on', '>', $year->ends_on->toDateString())
            ->limit(2)->get();

        return $next->count() === 1 ? $next->sole()->id : null;
    }

    public function maxActiveGrade(string $schoolId): ?int
    {
        $grade = SchoolClass::query()
            ->where(column: 'school_id', operator: '=', value: $schoolId)
            ->where(column: 'is_active', operator: '=', value: true)
            ->max('grade');

        return $grade === null ? null : (int) $grade;
    }
}
