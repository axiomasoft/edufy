<?php

declare(strict_types=1);

namespace Government\Domain\Showcase;

use InvalidArgumentException;

/**
 * Allowlisted columns for `gov_school_contingent_snapshots` (inv. 82).
 * Numeric aggregates and reference IDs only — no minor PII.
 */
final class GovContingentColumnAllowlist
{
    /** @var list<string> */
    private const COLUMNS = [
        'id',
        'school_id',
        'ministry_id',
        'academic_year_id',
        'snapshot_date',
        'form_regulation_ref',
        'form_okud',
        'reporting_year_label',
        'students_total',
        'students_by_grade',
        'admissions_count',
        'withdrawals_count',
        'graduates_count',
        'staff_total',
        'gia_participants_count',
        'gia_passed_count',
        'certificates_issued_count',
        'certificates_with_honors_count',
        'staff_by_category',
        'payload',
        'payload_schema_version',
        'submitted_at',
        'is_backfill',
        'completeness',
        'source_provenance',
        'created_at',
        'updated_at',
    ];

    /** @return list<string> */
    public static function all(): array
    {
        return self::COLUMNS;
    }

    public static function assertAllowed(string $column): void
    {
        if (! in_array($column, self::COLUMNS, true)) {
            throw new InvalidArgumentException('Column is outside gov contingent vitrine allowlist: '.$column);
        }
    }
}
