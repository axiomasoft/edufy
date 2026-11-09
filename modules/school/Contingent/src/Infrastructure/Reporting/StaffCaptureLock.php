<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;

/** Fence staff/vetting subjects and sanction projection/inbox predecessors before they execute. */
final readonly class StaffCaptureLock
{
    public function __construct(private ReportingCapture $capture) {}

    public function check(string $sql, array $bindings, Connection $connection): void
    {
        if ($connection->pretending() || ! self::requiresFence($sql, $bindings)) {
            return;
        }
        if ($connection !== DB::connection()) {
            throw new LogicException('Staff capture locks require the owning default connection');
        }
        $this->capture->lockBeforeMutation();
    }

    public static function requiresFence(string $sql, array $bindings): bool
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if (preg_match('/\bselect\b.*\bfor\s+(?:no\s+key\s+)?update\b/is', $sql)
            && preg_match('/\bidt_(?:school_staff|staff_verifications|staff_sanctions|sanction_projection_runs|sanction_projection_records)\b/i', $sql)) {
            return true;
        }

        return str_contains(strtolower($sql), 'pg_advisory_xact_lock')
            && is_string($bindings[0] ?? null)
            && ($bindings[0] === 'contingent.sanction_projection'
                || str_starts_with($bindings[0], 'contingent.staff_sanctions:'));
    }
}
