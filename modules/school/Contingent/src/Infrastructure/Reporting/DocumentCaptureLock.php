<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Reporting;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use LogicException;
use SchoolOrg\Contracts\ReportingCapture;

/** Fence education-document row prelocks before the owning source lock. */
final readonly class DocumentCaptureLock
{
    public function __construct(private ReportingCapture $capture) {}

    public function check(string $sql, array $bindings, Connection $connection): void
    {
        if ($connection->pretending() || ! self::requiresFence($sql)) {
            return;
        }
        if ($connection !== DB::connection()) {
            throw new LogicException('Document capture locks require the owning default connection');
        }
        $this->capture->lockBeforeMutation();
    }

    public static function requiresFence(string $sql): bool
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;

        // A SELECT inside installation DDL is not an application prelock.
        return preg_match('/^\s*select\b/i', $sql) === 1
            && preg_match('/\bfor\s+(?:(?:no\s+key\s+)?update|(?:key\s+)?share)\b/is', $sql) === 1
            && preg_match('/\bidt_education_documents\b/i', $sql) === 1;
    }
}
