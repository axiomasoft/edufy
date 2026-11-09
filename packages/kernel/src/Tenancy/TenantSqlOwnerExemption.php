<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Connection;

/** Narrow SQL-guard exemption registered by the owning module. */
interface TenantSqlOwnerExemption
{
    public function bypassesStatement(string $sql): bool;

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesPlatformRead(string $sql, array $frames): bool;

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSelect(string $table, array $frames): bool;

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool;
}
