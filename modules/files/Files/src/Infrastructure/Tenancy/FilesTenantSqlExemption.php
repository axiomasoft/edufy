<?php

declare(strict_types=1);

namespace Files\Infrastructure\Tenancy;

use Edufy\Kernel\Tenancy\TenantSqlOwnerExemption;
use Files\Infrastructure\Lifecycle\AttachmentRetentionHoldReader;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Illuminate\Database\Connection;

/** Same narrow Files reads the SQL guard used to name inline. */
final class FilesTenantSqlExemption implements TenantSqlOwnerExemption
{
    private const string SCHOOL_DIRECTORY = 'SELECT DISTINCT school_id FROM att_files WHERE school_id IS NOT NULL ORDER BY school_id';

    public function bypassesStatement(string $sql): bool
    {
        return false;
    }

    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        if ($sql !== self::SCHOOL_DIRECTORY) {
            return false;
        }

        foreach ($frames as $frame) {
            if (($frame['class'] ?? '') === FileRetentionPolicy::class && ($frame['function'] ?? '') === 'schoolIds') {
                return true;
            }
        }

        return false;
    }

    public function bypassesSelect(string $table, array $frames): bool
    {
        if ($table !== 'att_files') {
            return false;
        }

        foreach ($frames as $frame) {
            $class = $frame['class'] ?? null;
            if (is_string($class) && str_starts_with($class, AttachmentRetentionHoldReader::class)) {
                return true;
            }
        }

        return false;
    }

    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        return false;
    }
}
