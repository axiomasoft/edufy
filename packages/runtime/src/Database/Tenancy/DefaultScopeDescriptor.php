<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;

final readonly class DefaultScopeDescriptor implements ScopeDescriptor
{
    public const string DEFAULT_COLUMN = 'school_id';

    public function __construct(
        private TenantContext $tenant,
        private string $column = self::DEFAULT_COLUMN,
        private bool $nullableScope = false,
    ) {}

    public function type(): string
    {
        return $this->tenant->key()->type();
    }

    public function columnName(): ?string
    {
        return $this->column;
    }

    public function storedValue(): ?string
    {
        return $this->tenant->key()->storedValue();
    }

    public function allowsNullableScope(): bool
    {
        return $this->nullableScope;
    }

    public function withNullableScope(bool $allowed): self
    {
        return new self($this->tenant, $this->column, $allowed);
    }

    public static function forTable(
        TenantContext $tenant,
        TenantSqlCarrierPolicies $policies,
        string $table,
        string $column = self::DEFAULT_COLUMN,
    ): self {
        return new self(
            tenant: $tenant,
            column: $column,
            nullableScope: $policies->allowsNullableSchoolScope($table),
        );
    }
}
