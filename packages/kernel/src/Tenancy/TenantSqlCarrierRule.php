<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tenancy;

use Illuminate\Database\Connection;

/**
 * Owner rule for one of its own tables that the generic tenant SQL guard cannot decide by the school_id predicate
 * alone (two-school carriers, related-school children, append-only or platform-read carriers). Registered by the
 * owning module; the guard (edufy/runtime) knows no table or class names.
 */
interface TenantSqlCarrierRule
{
    /** @return list<string> tables of the owner this rule decides */
    public function tables(): array;

    /**
     * true: the statement is allowed for this table (the guard stops checking it); false: the generic school_id
     * rules apply; throw LogicException: denied.
     *
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool;
}
