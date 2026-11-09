<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Reporting;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;

/** Fence existing source-writer row/reference and advisory locks before they execute. */
final readonly class JournalCaptureLock
{
    public function __construct(private ReportingCapture $capture) {}

    public function check(string $sql, array $bindings, Connection $connection): void
    {
        if ($connection->pretending() || ! self::requiresFence($sql, $bindings)) {
            return;
        }
        if ($connection !== DB::connection()) {
            throw new LogicException('Journal capture locks require the owning default connection');
        }
        $this->capture->lockBeforeMutation();
    }

    public static function requiresFence(string $sql, array $bindings): bool
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        // A SELECT inside a function definition is DDL, not an application prelock.
        if (! preg_match('/^\s*select\b/i', $sql)) {
            return false;
        }
        if (preg_match('/\bselect\b.*\bfor\s+(?:(?:no\s+key\s+)?update|(?:key\s+)?share)\b/is', $sql)
            && preg_match('/\b(?:jrn_(?:marks|attendance|submissions|finalized_statements|gia_admissions|gia_results)|lsn_assignments)\b/i', $sql)) {
            return true;
        }

        return str_contains(strtolower($sql), 'pg_advisory_xact_lock')
            && is_string($bindings[0] ?? null)
            && (str_contains($bindings[0], ':attendance:')
                || str_starts_with($bindings[0], 'statement:')
                || str_starts_with($bindings[0], 'final-mark:')
                || str_starts_with($bindings[0], 'statement-corrections:'));
    }
}
