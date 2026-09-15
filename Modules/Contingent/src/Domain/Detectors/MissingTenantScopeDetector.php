<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\DB;

final readonly class MissingTenantScopeDetector
{
    private const ALLOWED_RELATED_SCHOOL_TABLES = ['idt_student_transfers'];

    /** @return list<string> */
    public function tableNames(): array
    {
        return DB::table('information_schema.tables as tables')
            ->where('tables.table_schema', 'public')
            ->whereIn('tables.table_name', [
                'idt_student_transfers',
                'idt_student_expulsions',
                'org_class_transfers',
                'idt_staff_verifications',
            ])
            ->whereNotIn('tables.table_name', self::ALLOWED_RELATED_SCHOOL_TABLES)
            ->whereNotExists(fn ($query) => $query->select('columns.table_name')
                ->from('information_schema.columns as columns')
                ->whereColumn('columns.table_schema', 'tables.table_schema')
                ->whereColumn('columns.table_name', 'tables.table_name')
                ->where('columns.column_name', 'school_id'))
            ->orderBy('tables.table_name')
            ->pluck('tables.table_name')
            ->all();
    }
}
