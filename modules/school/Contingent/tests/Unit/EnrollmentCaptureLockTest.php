<?php

declare(strict_types=1);

namespace Contingent\Tests\Unit;

use Contingent\Infrastructure\Enrollment\EnrollmentCaptureLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EnrollmentCaptureLockTest extends TestCase
{
    #[DataProvider('ownerLocks')]
    public function test_recognizes_existing_owner_prelocks(string $sql, array $bindings, bool $fence): void
    {
        self::assertSame($fence, EnrollmentCaptureLock::requiresFence($sql, $bindings));
    }

    public static function ownerLocks(): array
    {
        $rows = [];
        foreach (['idt_school_enrollments', 'idt_student_enrollments', 'idt_student_transfers',
            'idt_student_expulsions', 'idt_enrollment_leaves', 'idt_enrollment_orders', 'org_class_transfers'] as $table) {
            $rows[$table] = ['select * from "school"."'.$table.'" where "id" = ? limit 1 for update', ['id'], true];
        }

        return $rows + [
            'pair' => ['SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['enrollment:school:student'], true],
            'transfer' => ['SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['transfer:student'], true],
            'read only' => ['SELECT * FROM idt_school_enrollments', [], false],
            'shared counter recursion' => ['SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE', [], false],
            'unrelated lock' => ['SELECT * FROM idt_school_staff FOR UPDATE', [], false],
            'unrelated advisory' => ['SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['other:subject'], false],
            'comment' => ['SELECT 1 /* idt_school_enrollments FOR UPDATE */', [], false],
        ];
    }
}
