<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use InvalidArgumentException;

final class TenantSqlPolicyRegistry
{
    /** @var array<string, array{tenant_type: string, column: string}> */
    private array $tables = [];

    public function register(string $table, string $tenantType = 'school', string $column = 'school_id'): void
    {
        $table = strtolower(trim($table));
        if ($table === '' || trim($tenantType) === '' || trim($column) === '') {
            throw new InvalidArgumentException('Tenant SQL policy requires a table, tenant type and column.');
        }

        $this->tables[$table] = ['tenant_type' => $tenantType, 'column' => $column];
    }

    public function has(string $table): bool
    {
        return $this->policyFor($table) !== null;
    }

    /** @return array{tenant_type: string, column: string}|null */
    public function policyFor(string $table): ?array
    {
        return $this->tables[strtolower(trim($table))] ?? null;
    }

    /** @return array<string, array{tenant_type: string, column: string}> */
    public function all(): array
    {
        return $this->tables;
    }
}
