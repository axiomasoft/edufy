<?php

declare(strict_types=1);

namespace Journal\Tests\Unit;

use Journal\Infrastructure\Reporting\JournalCaptureLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JournalCaptureLockTest extends TestCase
{
    #[DataProvider('locks')]
    public function test_classifies_actual_writer_predecessors_and_excludes_reads(string $sql, array $bindings, bool $expected): void
    {
        self::assertSame($expected, JournalCaptureLock::requiresFence($sql, $bindings));
    }

    public static function locks(): array
    {
        $cases = [];
        foreach (['jrn_marks', 'jrn_attendance', 'jrn_submissions', 'lsn_assignments', 'jrn_finalized_statements', 'jrn_gia_admissions', 'jrn_gia_results'] as $table) {
            foreach (['UPDATE', 'NO KEY UPDATE', 'SHARE', 'KEY SHARE'] as $mode) {
                $cases[$table.' '.$mode] = ['SELECT * FROM "school"."'.$table.'" WHERE id=? FOR '.$mode, ['id'], true];
            }
        }
        foreach (['school:attendance:student', 'statement:school:key', 'final-mark:student:subject:period:term', 'statement-corrections:school'] as $key) {
            $cases[$key] = ['SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key], true];
        }

        return $cases + [
            'read' => ['SELECT * FROM jrn_marks', [], false],
            'counter recursion' => ['SELECT singleton FROM school.org_school_capture_epoch WHERE singleton FOR UPDATE', [], false],
            'other owner' => ['SELECT * FROM idt_school_staff FOR UPDATE', [], false],
            'other journal' => ['SELECT * FROM jrn_grade_scales FOR UPDATE', [], false],
            'comment' => ['SELECT 1 /* jrn_marks FOR UPDATE */', [], false],
            'line comment' => ["SELECT 1 -- jrn_marks FOR UPDATE\n", [], false],
            'unrelated advisory' => ['SELECT pg_advisory_xact_lock(hashtextextended(?,0))', ['other'], false],
            'missing advisory key' => ['SELECT pg_advisory_xact_lock(?)', [42], false],
            'migration function body' => ['CREATE FUNCTION journal_fixture() RETURNS void LANGUAGE plpgsql AS $$ BEGIN SELECT id FROM jrn_finalized_statements FOR UPDATE; END $$', [], false],
        ];
    }
}
