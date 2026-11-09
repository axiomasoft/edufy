<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use SchoolOrg\Contracts\ClassTermContext;
use SchoolOrg\Contracts\ClassTermSelection;
use SchoolOrg\Contracts\ClassTermTeachingSnapshot;

/** Pure synthetic projection; not a SQL or authority proof. */
final class SessionProjectionFixture
{
    public const TIME = '2026-11-05T17:00:00.000000Z';

    public static function id(int $n): string
    {
        return sprintf('019a0000-0000-7000-8000-%012d', $n);
    }

    public static function context(): ClassTermContext
    {
        return new ClassTermContext(new ClassTermSelection(self::id(1), self::id(2), self::id(3), self::id(4)),
            ['school' => ['timezone' => 'Europe/Astrakhan'], 'class' => ['grade' => 5],
                'term' => ['term_type' => 'quarter', 'number' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-10-31']], self::TIME, self::TIME);
    }

    public static function teaching(?ClassTermContext $context = null, array $groups = [], ?array $subjects = null): ClassTermTeachingSnapshot
    {
        $context ??= self::context();

        return new ClassTermTeachingSnapshot($context, $groups, $subjects ?? [self::subject()], self::TIME, self::TIME);
    }

    public static function subject(): array
    {
        return ['id' => self::id(10), 'school_id' => self::id(1), 'class_id' => self::id(2), 'group_id' => null,
            'discipline_id' => self::id(11), 'created_at' => self::TIME, 'updated_at' => self::TIME];
    }

    public static function row(): array
    {
        return ['id' => self::id(20), 'school_id' => self::id(1), 'class_id' => self::id(2), 'group_id' => null,
            'class_subject_id' => self::id(10), 'date' => '2025-09-05', 'period_id' => null, 'timetable_entry_id' => null,
            'status' => 'held', 'delivery_mode' => 'onsite', 'created_at' => self::TIME, 'updated_at' => self::TIME];
    }
}
