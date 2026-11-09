<?php

declare(strict_types=1);

namespace Contingent\Tests\Support;

use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;

/** Synthetic pure projections only; not an owner observation. */
final class RosterProjectionFixture
{
    public static function id(int $number): string
    {
        return sprintf('019a0000-0000-7000-8000-%012d', $number);
    }

    public static function context(): ClassTermContext
    {
        $s = new ClassTermSelection(self::id(1), self::id(2), self::id(3), self::id(4));

        return new ClassTermContext($s, ['school' => ['id' => $s->schoolId, 'timezone' => 'Europe/Astrakhan'],
            'class' => ['id' => $s->classId, 'grade' => 7], 'academic_year' => ['id' => $s->academicYearId],
            'term' => ['id' => $s->termId, 'term_type' => 'quarter', 'number' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31']],
            '2026-11-05T16:00:00Z', '2026-11-05T16:00:01Z');
    }

    public static function classRow(int $id, int $student, string $from = '2025-09-01', ?string $left = null, ?string $class = null): array
    {
        return ['id' => self::id($id), 'student_id' => self::id($student), 'school_id' => self::id(1), 'class_id' => $class ?? self::id(2),
            'enrolled_at' => $from, 'left_at' => $left, 'is_active' => $left === null, 'created_at' => null, 'updated_at' => null];
    }

    public static function schoolRow(int $id, int $student, string $from = '2025-09-01', ?string $left = null): array
    {
        return ['id' => self::id($id), 'student_id' => self::id($student), 'school_id' => self::id(1),
            'enrolled_at' => $from, 'left_at' => $left, 'status' => $left === null ? 'active' : 'left', 'created_at' => null, 'updated_at' => null];
    }
}
