<?php

declare(strict_types=1);

namespace Edufy\Runtime\Database\Tenancy;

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

    public function __construct(
        private readonly TenantSchoolColumnMetadataCache $schoolColumnCache,
        private readonly TenantSqlWriteOwnerRegistry $writeOwners,
        private readonly TenantSqlOwnerExemptionRegistry $ownerExemptions,
        private readonly TenantSqlCarrierPolicies $policies,
        private readonly Container $container,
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

            $this->inspecting = true;
            try {
                $schoolTable = $this->schoolColumnCache->hasSchoolColumn(connection: $connection, table: $table);
            } finally {
                $this->inspecting = false;
            }

            if ($select && $this->ownerExemptions->bypassesSelect(table: $table, frames: $frames)) {
                continue;
            }

            $rule = $this->policies->ruleFor($table);
            if ($rule !== null && $rule->decide(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection, tenant: $tenant)) {
                continue;
            }

            if (! $schoolTable) {
                continue;
            }

            if ($this->ownerExemptions->bypassesSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, connection: $connection)) {
                continue;
            }

            $this->checkSchoolCarrier(sql: $sql, bindings: $bindings, table: $table, frames: $frames, tenant: $tenant);
        }
    }

    /**
     * @param  list<mixed>  $bindings
     * @param  list<array<string, mixed>>  $frames
     */
    private function checkSchoolCarrier(string $sql, array $bindings, string $table, array $frames, TenantContext $tenant): void
    {
        $school = $tenant->key()->storedId();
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
            $index = array_search('school_id', $columns, true);

            if ($index === false || count($bindings) % count($columns) !== 0) {
                throw new LogicException('Школьный INSERT требует явный school_id.');
            }

            foreach (array_chunk($bindings, count($columns)) as $row) {
                $this->assertSchoolBinding($tenant, $row[$index]);
            }
        }

        if (! $isInsert) {
            // Поддерживаем однозначный конъюнктивный SQL; каждое вхождение таблицы требует собственного tenant-предиката.
            $hasAllowedNullableSchoolScope = $school !== null && $this->policies->allowsNullableSchoolScope($table)
                && preg_match('/\("?'.preg_quote($table, '/').'"?\."?school_id"?\s*=\s*\?\s+or\s+"?'.preg_quote($table, '/').'"?\."?school_id"?\s+is\s+null\)/i', $sql);

            if (! $hasAllowedNullableSchoolScope && preg_match("/\\b(or|union|with)\\b|--|\\/\\*|'/i", $sql)) {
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
                $predicate = '/"'.preg_quote($alias, '/').'"\."school_id"\s*'.($school === null ? 'is null' : '=\s*\?').'/i';
                if (! preg_match($predicate, $sql, $match, PREG_OFFSET_CAPTURE)) {
                    throw new LogicException('Каждый школьный SQL-носитель требует tenant-предикат.');
                }
                if ($school !== null) {
                    $this->assertSchoolBinding($tenant, $bindings[substr_count(substr($sql, 0, $match[0][1]), '?')] ?? null);
                }
            }
        } elseif (! $insertMatched) {
            throw new LogicException('Школьный INSERT поддерживает только явные VALUES.');
        }

        if (preg_match('/^\s*update\b.*?\bset\b(.*?)(?:\bwhere\b|$)/is', $sql, $update)
            && preg_match('/"?school_id"?\s*=\s*\?/', $update[1], $assignment, PREG_OFFSET_CAPTURE)) {
            $prefix = substr($sql, 0, strpos($sql, $update[1]) + $assignment[0][1]);
            $this->assertSchoolBinding($tenant, $bindings[substr_count($prefix, '?')] ?? null);
        }
    }

    private function assertSchoolBinding(TenantContext $tenant, mixed $schoolId): void
    {
        if ($schoolId !== null && ! is_string($schoolId)) {
            throw new LogicException('School binding must be a string or null.');
        }

        TenantKey::assertColumn($tenant, $schoolId);
    }
}
