<?php

declare(strict_types=1);

namespace Contingent\Tests\Unit;

use Contingent\Infrastructure\Reporting\StaffCaptureLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaffCaptureLockTest extends TestCase
{
    #[DataProvider('locks')]
    public function test_counter_precedes_staff_writer_prelocks(string $sql, array $bindings, bool $expected): void
    {
        self::assertSame($expected, StaffCaptureLock::requiresFence($sql, $bindings));
    }

    public static function locks(): array
    {
        $cases = [];
        foreach (['idt_school_staff', 'idt_staff_verifications', 'idt_staff_sanctions', 'idt_sanction_projection_runs', 'idt_sanction_projection_records'] as $table) {
            $cases[$table] = ['select * from "school"."'.$table.'" where "id"=? for update', ['id'], true];
        }

        return $cases + [
            'no key update' => ['SELECT * FROM idt_school_staff FOR NO KEY UPDATE', [], true],
            'projection before inbox' => ['SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['contingent.sanction_projection'], true],
            'user ground' => ['SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['contingent.staff_sanctions:user'], true],
            'read' => ['SELECT * FROM idt_school_staff', [], false],
            'counter recursion' => ['SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE', [], false],
            'enrollment owner' => ['SELECT * FROM idt_school_enrollments FOR UPDATE', [], false],
            'unrelated advisory' => ['SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['other'], false],
            'comment' => ['SELECT 1 /* idt_school_staff FOR UPDATE */', [], false],
        ];
    }
}
