<?php

declare(strict_types=1);

namespace Platform\Infrastructure\Tenancy;

use Illuminate\Database\Connection;
use Platform\Contracts\TenantSqlOwnerExemption;
use Platform\Contracts\TenantSqlOwnerExemptions;

/** Owner-registered exemptions. An empty registry allows nothing. */
final class TenantSqlOwnerExemptionRegistry implements TenantSqlOwnerExemptions
{
    /** @var list<TenantSqlOwnerExemption> */
    private array $exemptions = [];

    public function register(TenantSqlOwnerExemption $exemption): void
    {
        $this->exemptions[] = $exemption;
    }

    public function bypassesStatement(string $sql): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesStatement(sql: $sql)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesPlatformRead(string $sql, array $frames): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesPlatformRead(sql: $sql, frames: $frames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSelect(string $table, array $frames): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesSelect(table: $table, frames: $frames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    public function bypassesSchoolCarrier(string $sql, array $bindings, string $table, array $frames, Connection $connection): bool
    {
        foreach ($this->exemptions as $exemption) {
            if ($exemption->bypassesSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection)) {
                return true;
            }
        }

        return false;
    }
}
