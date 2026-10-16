<?php

declare(strict_types=1);

namespace Government\Domain\Showcase;

use InvalidArgumentException;

/**
 * Allowlisted columns for `gov_ministry_school_stats_daily` (inv. 82).
 * Numeric aggregates and reference IDs only — no minor PII.
 */
final class GovColumnAllowlist
{
    /** @var list<string> */
    private const COLUMNS = [
        'id',
        'ministry_id',
        'school_id',
        'date',
        'attendance_rate',
        'avg_mark',
        'students_active_count',
        'students_active_by_class',
        'classes_count',
        'staff_active_count',
        'source_provenance', // School-owned completeness/freshness/revision; null means unknown.
        'generation_id', // C2.2: projection generation reference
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
            throw new InvalidArgumentException('Column is outside gov vitrine allowlist: '.$column);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function filterPayload(array $payload): array
    {
        $allowed = array_fill_keys(self::COLUMNS, true);

        return array_intersect_key($payload, $allowed);
    }
}
