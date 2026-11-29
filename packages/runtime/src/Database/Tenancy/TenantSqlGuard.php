<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

use Closure;
use Edufy\Kernel\Tenancy\ScopeDescriptor;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptionRegistry;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Generic tenant SQL guard of every service with its own schema (review A F1, owner decision R1): raw access to a
 * table of the service that has a school_id column needs scoped Eloquent or a named write owner, and every
 * occurrence carries the current school predicate. Everything domain-specific comes from the owners through the
 * kernel registries: statement/read/select/carrier exemptions (TenantSqlOwnerExemptionRegistry), named write owners
 * (TenantSqlWriteOwnerRegistry), carrier rules and platform-wide-row tables (TenantSqlCarrierPolicies).
 * This class names no table, module or class of any owner.
 */
final class TenantSqlGuard
{
    private bool $inspecting = false;

    /** @param (Closure(string): ScopeDescriptor)|null $scopeResolver */
    public function __construct(
        private readonly TenantSchoolColumnMetadataCache $schoolColumnCache,
        private readonly TenantSqlWriteOwnerRegistry $writeOwners,
        private readonly TenantSqlOwnerExemptionRegistry $ownerExemptions,
        private readonly TenantSqlCarrierPolicies $policies,
        private readonly Container $container,
        private readonly ?Closure $scopeResolver = null,
    ) {}

    /** @param list<mixed> $bindings */
    public function check(string $sql, array $bindings, Connection $connection): void
    {
        $sql = preg_replace('/\/\*.*?\*\/|--[^\r\n]*/s', '', $sql) ?? $sql;
        if ($this->ownerExemptions->bypassesStatement(sql: $sql)) {
            return;
        }

        if ($this->inspecting || $connection->pretending() || ! preg_match('/^\s*(select|with|insert|update|delete)\b/i', $sql)) {
            return;
        }

        $connection->reconnectIfMissingConnection();

        preg_match_all('/\b(?:from|join|update|into)\s+(?:only\s+)?(?:"?\w+"?\.)?"?([a-z_][a-z0-9_]*)"?/i', $sql, $matches);
        $select = preg_match('/^\s*select\b/i', $sql) === 1;
        // TenantContext is scoped (per request/job); the guard is a connection-lifetime singleton.
        $tenant = $this->container->make(TenantContext::class);

        foreach (array_unique($matches[1]) as $table) {
            $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
            if ($tenant->isPlatform() && $this->ownerExemptions->bypassesPlatformRead(sql: $sql, frames: $frames)) {
                continue;
            }

            $scope = $this->resolveScope($tenant, $table);
            $column = $scope->columnName();
            $hasScopeColumn = false;
            if ($column !== null) {
                $this->inspecting = true;
                try {
                    $hasScopeColumn = $column === DefaultScopeDescriptor::DEFAULT_COLUMN
                        ? $this->schoolColumnCache->hasSchoolColumn(connection: $connection, table: $table)
                        : $this->schoolColumnCache->hasScopeColumn(connection: $connection, table: $table, column: $column);
                } finally {
                    $this->inspecting = false;
                }
            }

            if ($select && $this->ownerExemptions->bypassesSelect(table: $table, frames: $frames)) {
                continue;
            }

            $rule = $this->policies->ruleFor($table);
            if ($rule !== null && $rule->decide(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection, tenant: $tenant)) {
                continue;
            }

            if ($column === null || ! $hasScopeColumn) {
                continue;
            }

            if ($this->ownerExemptions->bypassesSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection)) {
                continue;
            }

            $this->checkSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, tenant: $tenant, scope: $scope, column: $column);
        }
    }

    private function resolveScope(TenantContext $tenant, string $table): ScopeDescriptor
    {
        if ($this->scopeResolver !== null) {
            return ($this->scopeResolver)($table);
        }

        if (! $this->container->bound(ScopeDescriptor::class)) {
            return DefaultScopeDescriptor::forTable($tenant, $this->policies, $table);
        }

        $scope = $this->container->make(ScopeDescriptor::class);
        if ($scope instanceof DefaultScopeDescriptor && ! $scope->allowsNullableScope() && $this->policies->allowsNullableSchoolScope($table)) {
            return $scope->withNullableScope(true);
        }

        return $scope;
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    private function checkSchoolCarrier(string $sql, array $bindings, string $table, array $frames, TenantContext $tenant, ScopeDescriptor $scope, string $column): void
    {
        $scopeValue = $scope->storedValue();
        $quotedColumn = preg_quote($column, '/');
        $eloquent = false;
        $owner = false;
        foreach ($frames as $frame) {
            $class = $frame['class'] ?? '';
            $eloquent = $eloquent || $class === Builder::class || $class === Model::class;
            $owner = $owner || $this->writeOwners->allowsFrame(class: $class !== '' ? $class : null, method: (string) ($frame['function'] ?? ''));
        }

        if (! $eloquent && ! $owner) {
            throw new LogicException('Raw-доступ к школьному носителю вне allowlist запрещён.');
        }

        $isInsert = preg_match('/^\s*insert\b/i', $sql) === 1;

        $insertMatched = preg_match('/^\s*insert\s+into\s+"?'.preg_quote($table, '/').'"?\s*\((.*?)\)\s*values\s*(.*)$/is', $sql, $insert) === 1;
        if ($insertMatched) {
            $columns = array_map(fn (string $column): string => trim($column, ' "'), explode(',', $insert[1]));
            $index = array_search($column, $columns, true);

            if ($index === false || count($bindings) % count($columns) !== 0) {
                throw new LogicException($column === DefaultScopeDescriptor::DEFAULT_COLUMN
                    ? 'Школьный INSERT требует явный school_id.'
                    : 'Scoped INSERT requires an explicit '.$column.' column.');
            }

            foreach (array_chunk($bindings, count($columns)) as $row) {
                $this->assertScopeBinding($tenant, $scope, $column, $row[$index]);
            }
        }

        if (! $isInsert) {
            // Поддерживаем однозначный конъюнктивный SQL; каждое вхождение таблицы требует собственного tenant-предиката.
            $ambiguitySql = $sql;
            if ($scopeValue !== null && ($scope->allowsNullableScope()
                || ($column === DefaultScopeDescriptor::DEFAULT_COLUMN && $this->policies->allowsNullableSchoolScope($table)))) {
                $qualified = '"?'.preg_quote($table, '/').'"?\."?'.$quotedColumn.'"?';
                $nullablePredicate = '/\('.$qualified.'\s*=\s*\?\s+or\s+'.$qualified.'\s+is\s+null\)/i';
                $ambiguitySql = preg_replace($nullablePredicate, '', $sql) ?? $sql;
            }

            if (preg_match("/\\b(or|union|with)\\b|--|\\/\\*|'/i", $ambiguitySql)) {
                throw new LogicException('Неоднозначный школьный SQL требует отдельного scoped repository.');
            }
            preg_match_all('/\b(?:from|join|update)\s+(?:only\s+)?(?:"?\w+"?\.)?"?'.preg_quote($table, '/').'"?(?![a-z0-9_])(?:\s+(?:as\s+)?(?!where\b|set\b|on\b|join\b|inner\b|left\b|right\b|order\b|limit\b|for\b)"?([a-z_][a-z0-9_]*)"?)?/i', $sql, $occurrences, PREG_SET_ORDER);
            if ($occurrences === []) {
                throw new LogicException('Не распознан школьный SQL-носитель.');
            }
            $aliases = [];
            foreach ($occurrences as $occurrence) {
                $alias = $occurrence[1] ?? $table;
                if (in_array($alias, $aliases, true)) {
                    throw new LogicException('Каждое вхождение школьного носителя требует уникальный alias.');
                }
                $aliases[] = $alias;
                $predicate = '/"'.preg_quote($alias, '/').'"\."'.$quotedColumn.'"\s*'.($scopeValue === null ? 'is null' : '=\s*\?').'/i';
                if (! preg_match($predicate, $sql, $match, PREG_OFFSET_CAPTURE)) {
                    throw new LogicException('Каждый школьный SQL-носитель требует tenant-предикат.');
                }
                if ($scopeValue !== null) {
                    $this->assertScopeBinding($tenant, $scope, $column, $bindings[substr_count(substr($sql, 0, $match[0][1]), '?')] ?? null);
                }
            }
        } elseif (! $insertMatched) {
            throw new LogicException('Школьный INSERT поддерживает только явные VALUES.');
        }

        if (preg_match('/^\s*update\b.*?\bset\b(.*?)(?:\bwhere\b|$)/is', $sql, $update)
            && preg_match('/"?'.$quotedColumn.'"?\s*=\s*\?/', $update[1], $assignment, PREG_OFFSET_CAPTURE)) {
            $prefix = substr($sql, 0, strpos($sql, $update[1]) + $assignment[0][1]);
            $this->assertScopeBinding($tenant, $scope, $column, $bindings[substr_count($prefix, '?')] ?? null);
        }
    }

    private function assertScopeBinding(TenantContext $tenant, ScopeDescriptor $scope, string $column, mixed $value): void
    {
        if ($column === DefaultScopeDescriptor::DEFAULT_COLUMN && ($scope instanceof DefaultScopeDescriptor || $scope instanceof TenantKey)) {
            if ($value !== null && ! is_string($value)) {
                throw new LogicException('School binding must be a string or null.');
            }

            TenantKey::assertColumn($tenant, $value);

            return;
        }

        TenantKey::assertScopeValue($scope, $value);
    }
}
