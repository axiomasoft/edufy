<?php

declare(strict_types=1);

namespace Contingent\Tests\Unit;

use Contingent\Infrastructure\Reporting\DocumentCaptureLock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocumentCaptureLockTest extends TestCase
{
    #[DataProvider('locks')]
    public function test_document_row_prelocks_take_counter_first(string $sql, bool $expected): void
    {
        self::assertSame($expected, DocumentCaptureLock::requiresFence($sql));
    }

    public static function locks(): array
    {
        return [
            ['select * from "school"."idt_education_documents" where "id"=? for update', true],
            ['SELECT id FROM idt_education_documents FOR NO KEY UPDATE', true],
            ['SELECT id FROM school.idt_education_documents FOR SHARE', true],
            ['SELECT id FROM school.idt_education_documents FOR KEY SHARE', true],
            ['/* owner */ SELECT id FROM school.idt_education_documents FOR UPDATE NOWAIT', true],
            ['SELECT * FROM idt_education_documents', false],
            ['SELECT 1 /* idt_education_documents FOR UPDATE */', false],
            ["SELECT 1 -- idt_education_documents FOR UPDATE\n", false],
            ['SELECT id FROM idt_school_staff FOR UPDATE', false],
            ['SELECT singleton FROM school.org_school_capture_epoch FOR UPDATE', false],
            ['CREATE FUNCTION example() RETURNS void AS $$ SELECT id FROM idt_education_documents FOR UPDATE $$ LANGUAGE sql', false],
        ];
    }
}
