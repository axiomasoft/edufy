<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Billium\Core\Database\BilliumSchemaSetProvider;
use Billium\Core\Database\ExecutionSchemaSetProvider;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        foreach (app('migrator')->paths() as $path) {
            if (str_contains(strtolower($path), 'billium')) {
                throw new LogicException('Billium package migrations must be host-managed');
            }
        }
        $db = DB::connection();
        if (config('packman.schema.auto_load_migrations') !== false || config('billium.schema') !== 'commerce'
            || config('edufy-billing-host.rls.enforce_for_table_owner') !== false
            || ! OwnerAdmission::installationLogin($db)
            || $db->scalar('SELECT current_schema()') !== 'commerce') {
            throw new LogicException('Billium requires the commerce migrator and host-managed migrations');
        }
        $sets = [...(new BilliumSchemaSetProvider)->sets(), ...(new ExecutionSchemaSetProvider)->sets()];
        $files = [];
        foreach ($sets as $set) {
            foreach (glob($set->path.'/*.php') as $path) {
                $files[basename($path)] = $path;
            }
        }
        ksort($files);
        if (count($files) !== 30) {
            throw new LogicException('Unexpected Billium migration inventory');
        }

        $db->transaction(function () use ($db, $files): void {
            // migrate:fresh removes tables and triggers but leaves standalone functions.
            if (OwnerAdmission::guardedDatabaseOwner($db)) {
                $this->dropPackageFunctions($db);
            }

            // Default Edufy CRUD/EXECUTE would leak into package grants. Suspend only the
            // recorded runtime defaults for this owner/schema and restore them in the same commit.
            $defaults = $db->select(<<<'SQL'
                SELECT CASE d.defaclobjtype WHEN 'r' THEN 'TABLES' WHEN 'S' THEN 'SEQUENCES'
                       WHEN 'f' THEN 'FUNCTIONS' END AS kind, a.privilege_type AS privilege
                FROM pg_default_acl d CROSS JOIN LATERAL aclexplode(d.defaclacl) a
                WHERE d.defaclnamespace='commerce'::regnamespace AND d.defaclrole=current_user::regrole
                  AND d.defaclobjtype IN ('r','S','f') AND a.grantee='commerce_runtime'::regrole
                SQL);
            foreach ($defaults as $grant) {
                $db->unprepared("ALTER DEFAULT PRIVILEGES IN SCHEMA commerce REVOKE {$grant->privilege} ON {$grant->kind} FROM commerce_runtime");
            }
            foreach ($files as $file) {
                (require $file)->up();
            }
            foreach ($defaults as $grant) {
                $db->unprepared("ALTER DEFAULT PRIVILEGES IN SCHEMA commerce GRANT {$grant->privilege} ON {$grant->kind} TO commerce_runtime");
            }
            $db->unprepared('GRANT SELECT, INSERT ON commerce.billium_authority_route, commerce.billium_intent_binding TO commerce_runtime;
                GRANT UPDATE (executor_ref, previous_executor_ref, routing_epoch) ON commerce.billium_authority_route TO commerce_runtime');
            $this->installPolicies($db);
            if ($db->scalar(<<<'SQL'
                SELECT EXISTS (
                  SELECT FROM pg_class WHERE relnamespace='public'::regnamespace AND starts_with(relname,'billium_')
                  UNION ALL SELECT FROM pg_proc WHERE pronamespace='public'::regnamespace AND starts_with(proname,'billium_')
                  UNION ALL SELECT FROM pg_trigger t JOIN pg_class c ON c.oid=t.tgrelid
                    WHERE c.relnamespace='public'::regnamespace AND starts_with(t.tgname,'billium_'))
                SQL)) {
                throw new LogicException('Public schema contains Billium objects');
            }
        });
    }

    private function installPolicies(Connection $db): void
    {
        $columns = [];
        foreach ($db->select("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='commerce' AND starts_with(table_name,'billium_')") as $row) {
            $columns[$row->table_name][] = $row->column_name;
        }
        if (count($columns) !== config('edufy-billing-host.rls.total_tables_expected')) {
            throw new LogicException('Unexpected Billium relation inventory');
        }
        $foreignKeys = [];
        foreach ($db->select(<<<'SQL'
            SELECT c.relname AS child, p.relname AS parent,
                   string_agg(format('p.%I = %I.%I', pa.attname, c.relname, ca.attname), ' AND ' ORDER BY k.ord) AS predicate
            FROM pg_constraint f JOIN pg_class c ON c.oid=f.conrelid JOIN pg_class p ON p.oid=f.confrelid
            CROSS JOIN LATERAL unnest(f.conkey, f.confkey) WITH ORDINALITY k(child_col,parent_col,ord)
            JOIN pg_attribute ca ON ca.attrelid=c.oid AND ca.attnum=k.child_col
            JOIN pg_attribute pa ON pa.attrelid=p.oid AND pa.attnum=k.parent_col
            WHERE f.contype='f' AND c.relnamespace='commerce'::regnamespace AND p.relnamespace=c.relnamespace
            GROUP BY f.oid,c.relname,p.relname
            SQL) as $fk) {
            $foreignKeys[$fk->child][$fk->parent] = $fk->predicate;
        }

        foreach (config('edufy-billing-host.rls.scope_groups') as $group => $definition) {
            $tables = $definition['tables'] ?? array_keys($definition['parents']);
            if (count($tables) !== $definition['expected_count']) {
                throw new LogicException("Billium RLS group size differs for {$group}");
            }
            foreach ($tables as $table) {
                if (! isset($columns[$table]) || array_diff($definition['columns'] ?? [], $columns[$table]) !== []) {
                    throw new LogicException("Billium scope columns differ for {$table}");
                }
                if (isset($definition['parents'])) {
                    $parent = $definition['parents'][$table];
                    $join = $foreignKeys[$table][$parent] ?? throw new LogicException("Missing scope FK for {$table}");
                    $predicate = "EXISTS (SELECT FROM commerce.{$parent} p WHERE {$join})";
                } else {
                    $predicate = $definition['predicate'];
                }
                // Ten nominal D1 tables gained environment at this pin. Keep their stronger isolation.
                if ($group === 'group_d1_seller_only' && in_array('environment', $columns[$table], true)) {
                    $predicate .= " AND environment = NULLIF(pg_catalog.current_setting('billium.environment', true), '')";
                }
                unset($columns[$table]);
                $qualified = 'commerce.'.$table;
                // Replace the package permissive policies. An additional permissive policy would OR the predicates.
                foreach ($db->select("SELECT quote_ident(policyname) AS name FROM pg_policies WHERE schemaname='commerce' AND tablename=?", [$table]) as $policy) {
                    $db->unprepared("DROP POLICY {$policy->name} ON {$qualified}");
                }
                $db->unprepared("ALTER TABLE {$qualified} ENABLE ROW LEVEL SECURITY");
                $db->unprepared("CREATE POLICY {$group} ON {$qualified} USING ({$predicate}) WITH CHECK ({$predicate})");
            }
        }
        $installed = $db->scalar(<<<'SQL'
            SELECT count(*) FROM pg_class c
            WHERE c.relnamespace = 'commerce'::regnamespace AND c.relkind IN ('r', 'p')
              AND starts_with(c.relname, 'billium_') AND c.relrowsecurity AND NOT c.relforcerowsecurity
              AND (SELECT count(*) FROM pg_policy p WHERE p.polrelid=c.oid) = 1
            SQL);
        if ($installed !== config('edufy-billing-host.rls.total_tables_expected')) {
            throw new LogicException('Incomplete Billium RLS installation');
        }
        if ($columns !== []) {
            throw new LogicException('Unclassified Billium tables: '.implode(', ', array_keys($columns)));
        }
    }

    public function down(): void
    {
        $error = 'Billium schema teardown is forbidden outside the current run-owned disposable clean-install database';
        try {
            OwnerAdmission::require('commerce.migrations.execute');
        } catch (Throwable $cause) {
            throw new LogicException($error, previous: $cause);
        }
        $run = getenv('TEST_RUN_ID');
        if (getenv('EDUFY_DB_DISPOSABLE') !== '1' || ! is_string($run) || ! preg_match('/\A[a-z][a-z0-9_]{0,31}\z/', $run)) {
            throw new LogicException($error);
        }
        $db = DB::connection();
        $identity = $db->selectOne("SELECT datname, shobj_description(oid,'pg_database') AS marker FROM pg_database WHERE datname=current_database()");
        if ($identity?->datname !== 'edufy_clean_'.$run || $identity->marker !== 'edufy-test-run:'.$run) {
            throw new LogicException($error);
        }
        $db->transaction(function () use ($db): void {
            foreach (['v' => 'VIEW', 'm' => 'MATERIALIZED VIEW', 'r' => 'TABLE', 'p' => 'TABLE', 'S' => 'SEQUENCE'] as $kind => $type) {
                $names = $db->scalar("SELECT string_agg(format('commerce.%I', relname), ', ' ORDER BY relname) FROM pg_class WHERE relnamespace='commerce'::regnamespace AND relkind=? AND starts_with(relname,'billium_')", [$kind]);
                if ($names !== null) {
                    $db->unprepared("DROP {$type} {$names} CASCADE");
                }
            }
            $this->dropPackageFunctions($db);
            foreach ($db->select("SELECT quote_ident(typname) AS name FROM pg_type WHERE typnamespace='commerce'::regnamespace AND starts_with(typname,'billium_') ORDER BY 1") as $type) {
                $db->unprepared("DROP TYPE IF EXISTS commerce.{$type->name} CASCADE");
            }
        });
    }

    private function dropPackageFunctions(Connection $db): void
    {
        foreach ($db->select("SELECT format('commerce.%I(%s)', proname, pg_get_function_identity_arguments(oid)) AS signature FROM pg_proc WHERE pronamespace='commerce'::regnamespace AND starts_with(proname,'billium_') ORDER BY 1") as $routine) {
            $db->unprepared("DROP ROUTINE IF EXISTS {$routine->signature} CASCADE");
        }
    }
};
