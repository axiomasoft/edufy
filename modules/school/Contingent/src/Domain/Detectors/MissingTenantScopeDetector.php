<?php

declare(strict_types=1);

namespace Contingent\Domain\Detectors;

use Illuminate\Support\Facades\Schema;

final readonly class MissingTenantScopeDetector
{
    /** @var list<string> */
    private const TABLES_TO_CHECK = [
        'idt_student_expulsions',
        'org_class_transfers',
        'idt_staff_verifications',
    ];

    /** @return list<string> */
    public function tableNames(): array
    {
        $missing = [];
        foreach (self::TABLES_TO_CHECK as $table) {
            if (! Schema::hasColumn($table, 'school_id')) {
                $missing[] = $table;
            }
        }
        sort($missing);

        return $missing;
    }
}
