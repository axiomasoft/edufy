<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

/** Full enforcement — P2.5 EnrollmentService. C1.1: moved from tests/Arch into the Contingent owner suite. */
it('inv95 keeps enrollment writes in Contingent Application and transfers reference enrollments only by their endpoints', function (): void {
    $violations = [];

    foreach (File::allFiles(dirname(base_path(), 2).'/modules/school/Contingent/src') as $file) {
        $path = str_replace(dirname(base_path(), 2).'/', '', $file->getPathname());

        if (! $file->isFile() || str_contains($path, '/Application/')) {
            continue;
        }

        $contents = File::get($file->getPathname());
        $writesEnrollment = preg_match(
            '/(?:StudentEnrollment|SchoolEnrollment)::(?:create|forceCreate|insert|insertGetId|upsert|update|delete|destroy)\s*\(/',
            $contents,
        ) === 1;
        $writesEnrollmentTable = preg_match(
            "/DB::table\(\s*['\"]idt_(?:student|school)_enrollments['\"]\s*\).*->(?:insert|insertGetId|upsert|update|delete)\s*\(/s",
            $contents,
        ) === 1;

        if ($writesEnrollment || $writesEnrollmentTable) {
            $violations[] = $path;
        }
    }

    $transferEnrollmentColumns = DB::table('information_schema.table_constraints as constraint')
        ->join('information_schema.key_column_usage as key_column', function ($join): void {
            $join->on('constraint.constraint_name', '=', 'key_column.constraint_name')
                ->on('constraint.table_schema', '=', 'key_column.table_schema');
        })
        ->join('information_schema.constraint_column_usage as referenced_column', function ($join): void {
            $join->on('constraint.constraint_name', '=', 'referenced_column.constraint_name')
                ->on('constraint.table_schema', '=', 'referenced_column.constraint_schema');
        })
        ->where('constraint.table_schema', DB::raw('current_schema()'))
        ->where('constraint.table_name', 'idt_student_transfers')
        ->where('referenced_column.table_name', 'idt_school_enrollments')
        ->orderBy('key_column.column_name')
        ->pluck('key_column.column_name')
        ->all();

    expect($violations)->toBe([])
        ->and($transferEnrollmentColumns)->toBe(['from_enrollment_id', 'to_enrollment_id']);
});
