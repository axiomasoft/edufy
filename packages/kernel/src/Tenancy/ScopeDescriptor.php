<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

interface ScopeDescriptor
{
    /** Logical scope type (e.g. 'school', 'platform', 'workspace'). */
    public function type(): string;

    /**
     * SQL column name enforcing row isolation (e.g. 'workspace_id'),
     * or null when this descriptor does not isolate by a single column.
     */
    public function columnName(): ?string;

    /**
     * Expected value stored in columnName() for the active context:
     * - non-empty string (e.g. UUID) for a scoped tenant;
     * - null for a platform/global scope;
     * - throws LogicException if the active scope type is forbidden from storing columnName().
     */
    public function storedValue(): ?string;

    /**
     * Whether rows with columnName() IS NULL are permitted alongside the active scoped value
     * for the given table/policy (used for platform-wide fallback rows).
     */
    public function allowsNullableScope(): bool;
}
