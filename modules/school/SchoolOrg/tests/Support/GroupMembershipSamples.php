<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Support;

use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;

/** Explicit synthetic projections; no principal, policy or historical completeness qualification. */
final class GroupMembershipSamples
{
    public static function id(int $n): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $n);
    }

    public static function context(array $term = []): ClassTermContext
    {
        $scope = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/AttendanceReports/draft-missing.json'), true, flags: JSON_THROW_ON_ERROR)['scope'];

        return new ClassTermContext(new ClassTermSelection($scope['school_id'], $scope['class_id'], $scope['academic_year_id'], $scope['term_id']),
            ['school' => ['timezone' => $scope['timezone']], 'class' => ['grade' => $scope['grade']],
                'term' => [...array_intersect_key($scope, array_flip(['term_type', 'starts_on', 'ends_on'])), 'number' => $scope['term_number'], ...$term]],
            '2026-11-06T00:00:00Z', '2026-11-06T00:00:01Z');
    }

    public static function teaching(?ClassTermContext $context = null, array $change = []): ClassTermTeachingSnapshot
    {
        $context ??= self::context();
        $group = ['id' => self::id(1), 'school_id' => $context->selection->schoolId,
            'academic_year_id' => $context->selection->academicYearId, 'class_id' => $context->selection->classId,
            'kind' => 'language', 'is_active' => false, 'created_at' => '2025-09-01T00:00:00Z', 'updated_at' => '2025-09-01T00:00:00Z'];

        return new ClassTermTeachingSnapshot($context, [[...$group, ...$change], [...$group, 'id' => self::id(2), 'class_id' => null, 'kind' => 'stream']], [],
            '2026-11-06T00:00:02Z', '2026-11-06T00:00:03Z');
    }

    public static function row(array $change = []): array
    {
        $context = self::context();

        return [...['id' => self::id(3), 'school_id' => $context->selection->schoolId, 'group_id' => self::id(1), 'student_id' => self::id(4),
            'joined_at' => $context->facts['term']['starts_on'], 'left_at' => null,
            'created_at' => '2025-09-01T00:00:00Z', 'updated_at' => '2025-09-01T00:00:00Z'], ...$change];
    }
}
