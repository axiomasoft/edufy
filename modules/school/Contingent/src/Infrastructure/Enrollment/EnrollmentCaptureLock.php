<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Enrollment;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;

/** Fence the owner's existing FSM/endpoint/order/pair locks before SQL execution. DML capture is in SQL. */
final readonly class EnrollmentCaptureLock
{
    public function __construct(private ReportingCapture $capture) {}

    public function check(string $sql, array $bindings, Connection $connection): void
    {
        if ($connection->pretending() || ! self::requiresFence($sql, $bindings)) {
            return;
        }
        if ($connection !== DB::connection()) {
            throw new LogicException('Enrollment capture locks require the owning default connection');
        }
        $this->capture->lockBeforeMutation();
    }

    public static function requiresFence(string $sql, array $bindings): bool
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if (preg_match('/\bselect\b.*\bfor\s+(?:no\s+key\s+)?update\b/is', $sql)
            && preg_match('/\b(?:idt_(?:school_enrollments|student_enrollments|student_transfers|student_expulsions|enrollment_leaves|enrollment_orders)|org_class_transfers)\b/i', $sql)) {
            return true;
        }

        return str_contains(strtolower($sql), 'pg_advisory_xact_lock')
            && is_string($bindings[0] ?? null)
            && (str_starts_with($bindings[0], 'enrollment:') || str_starts_with($bindings[0], 'transfer:'));
    }
}
