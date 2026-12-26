<?php

declare(strict_types=1);

namespace Edufy\Kernel\Database;

use InvalidArgumentException;

/**
 * Deterministic PostgreSQL 19 InitPlan RLS policy SQL generator (S08).
 */
final class RlsPolicyBuilder
{
    private const string IDENT_PATTERN = '/^[a-z_][a-z0-9_]{0,62}$/D';

    /**
     * @return list<string>
     */
    #[\NoDiscard]
    public static function enableForceAndTenantPolicies(
        string $schema,
        string $table,
        string $tenantColumn,
        string $gucName,
        bool $appendOnly = false,
    ): array {
        self::assertIdent($schema, 'schema');
        self::assertIdent($table, 'table');
        self::assertIdent($tenantColumn, 'tenantColumn');
        if (preg_match('/^[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*$/D', $gucName) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid GUC name "%s".', $gucName));
        }

        $fq = sprintf('"%s"."%s"', $schema, $table);
        $predicate = sprintf(
            '"%s" = (SELECT NULLIF(pg_catalog.current_setting(\'%s\', true), \'\'))::uuid',
            $tenantColumn,
            $gucName,
        );

        $stmts = [
            "ALTER TABLE {$fq} ENABLE ROW LEVEL SECURITY",
            "ALTER TABLE {$fq} FORCE ROW LEVEL SECURITY",
            "DROP POLICY IF EXISTS {$table}_tenant_select ON {$fq}",
            "CREATE POLICY {$table}_tenant_select ON {$fq} FOR SELECT USING ({$predicate})",
            "DROP POLICY IF EXISTS {$table}_tenant_insert ON {$fq}",
            "CREATE POLICY {$table}_tenant_insert ON {$fq} FOR INSERT WITH CHECK ({$predicate})",
        ];

        if (! $appendOnly) {
            $stmts[] = "DROP POLICY IF EXISTS {$table}_tenant_update ON {$fq}";
            $stmts[] = "CREATE POLICY {$table}_tenant_update ON {$fq} FOR UPDATE USING ({$predicate}) WITH CHECK ({$predicate})";
            $stmts[] = "DROP POLICY IF EXISTS {$table}_tenant_delete ON {$fq}";
            $stmts[] = "CREATE POLICY {$table}_tenant_delete ON {$fq} FOR DELETE USING ({$predicate})";
        }

        return $stmts;
    }

    private static function assertIdent(string $name, string $role): void
    {
        if (preg_match(self::IDENT_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf('Invalid SQL identifier for %s: "%s".', $role, $name));
        }
    }
}
