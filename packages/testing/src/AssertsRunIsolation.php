<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Illuminate\Support\Facades\DB;

/**
 * Isolation evidence for tests booted by ServiceTestCase: which module providers this run registered, that the
 * modules of named other services are not even loadable, that the connection is this run's database on the service
 * schema, and which installed tables / foreign keys exist. Ownership facts come from the workspace (module
 * composer.json, apps/<s>/service.json, the app's bootstrap/catalog/data-ownership.json); the test names the
 * modules and services it expects — no domain knowledge here.
 */
trait AssertsRunIsolation
{
    /** @return array<string, string> module name => provider class, for every module of the given service */
    protected function moduleProviders(string $service): array
    {
        $out = [];
        foreach (glob($this->workspaceRoot().'/modules/'.$service.'/*/composer.json') ?: [] as $file) {
            $composer = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($composer['extra']['laravel']['providers'] ?? [] as $provider) {
                $out[basename(dirname($file))] = $provider;
            }
        }
        ksort($out);

        return $out;
    }

    /** @return list<string> modules of this service whose provider the application registered, sorted */
    protected function registeredModules(): array
    {
        $loaded = $this->app->getLoadedProviders();
        $out = [];
        foreach ($this->moduleProviders($this->serviceId()) as $module => $provider) {
            if (isset($loaded[$provider])) {
                $out[] = $module;
            }
        }
        sort($out);

        return $out;
    }

    /** True when the runner narrowed the composition (module application suite). */
    protected function isNarrowedComposition(): bool
    {
        return (getenv('EDUFY_TEST_PROVIDERS') ?: '') !== '';
    }

    protected function assertServicesNotLoadable(string ...$services): void
    {
        $checked = 0;
        foreach ($services as $service) {
            self::assertNotSame($this->serviceId(), $service, 'a service cannot be foreign to itself');
            $providers = $this->moduleProviders($service);
            self::assertNotSame([], $providers, "no modules of service {$service} found to check");
            foreach ($providers as $module => $provider) {
                self::assertFalse(class_exists($provider), "{$module} ({$provider}) of service {$service} is loadable in {$this->serviceId()}");
                $checked++;
            }
        }
        self::assertGreaterThan(0, $checked);
    }

    /** The connection is this run's database (edufy_<TEST_RUN_ID>_test) on the service schema; returns the schema. */
    protected function assertOwnRunDatabase(): string
    {
        $schema = $this->serviceManifestData()['db']['schema'] ?? null;
        self::assertIsString($schema, 'service without a schema');
        $row = DB::selectOne('SELECT current_database() AS db, current_schema() AS schema');
        self::assertSame(TestResourceGuard::databaseName(), $row->db);
        self::assertSame($schema, $row->schema);
        // Owner-boundary runs migrate their declared owner fixtures (and provision's technical schema `integration`) into
        // this run database; tools/bin/test lists exactly those schemas. Anything else is a leak.
        $fixtures = json_decode((string) (getenv('EDUFY_TEST_FIXTURE_SCHEMAS') ?: '[]'), true);
        $allowed = [$schema, 'pg_catalog', 'information_schema', ...array_values(array_filter(is_array($fixtures) ? $fixtures : [], 'is_string'))];
        $elsewhere = DB::select("SELECT n.nspname || '.' || c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE c.relkind IN ('r', 'p', 'v', 'm') AND n.nspname <> ALL (?::text[]) AND n.nspname NOT LIKE 'pg_toast%'", ['{'.implode(',', array_map(static fn (string $s): string => '"'.addcslashes($s, '"\\').'"', $allowed)).'}']);
        self::assertSame([], array_column($elsewhere, 'name'), 'tables outside the service schema in the run database');

        return $schema;
    }

    /**
     * Every installed table catalogued for this service belongs to one of $modules (uncatalogued framework tables of
     * edufy/runtime are returned separately); every installed-status table of $modules is installed.
     *
     * @param  list<string>  $modules
     * @return array{owned: array<string, list<string>>, uncatalogued: list<string>}
     */
    protected function assertInstalledTablesBelongTo(array $modules): array
    {
        $schema = $this->assertOwnRunDatabase();
        $installed = array_column(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = ?', [$schema]), 'tablename');
        $owner = $this->catalogTableOwners();
        $owned = [];
        $uncatalogued = [];
        foreach ($installed as $table) {
            if (! isset($owner[$table])) {
                $uncatalogued[] = $table;

                continue;
            }
            self::assertContains($owner[$table]['module'], $modules, "table {$table} of module {$owner[$table]['module']} is installed");
            $owned[$owner[$table]['module']][] = $table;
        }
        foreach ($owner as $table => $o) {
            if (in_array($o['module'], $modules, true) && $o['installed']) {
                self::assertContains($table, $installed, "table {$table} of module {$o['module']} is not installed");
            }
        }
        ksort($owned);
        sort($uncatalogued);

        return ['owned' => $owned, 'uncatalogued' => $uncatalogued];
    }

    /** @return list<string> "from_table -> to_table" foreign keys of the service schema between the two module sets */
    protected function foreignKeysBetween(array $fromModules, array $toModules): array
    {
        $owner = $this->catalogTableOwners();
        $rows = DB::select("SELECT c.relname AS from_table, r.relname AS to_table FROM pg_constraint k
            JOIN pg_class c ON c.oid = k.conrelid JOIN pg_class r ON r.oid = k.confrelid JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE k.contype = 'f' AND n.nspname = current_schema() ORDER BY 1, 2");
        $out = [];
        foreach ($rows as $row) {
            if (in_array($owner[$row->from_table]['module'] ?? null, $fromModules, true)
                && in_array($owner[$row->to_table]['module'] ?? null, $toModules, true)) {
                $out[] = $row->from_table.' -> '.$row->to_table;
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<string, array{module: string, installed: bool}> table => owner module (this service's catalog) */
    private function catalogTableOwners(): array
    {
        $catalog = json_decode((string) file_get_contents($this->app->basePath('bootstrap/catalog/data-ownership.json')), true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        foreach ($catalog['objects'] as $object) {
            if ($object['kind'] === 'table' && ($object['owner_service'] ?? null) === $this->serviceId()) {
                $out[$object['name']] = ['module' => $object['owner_module'],
                    'installed' => ($object['status'] ?? '') === 'installed_per_service_schema'];
            }
        }

        return $out;
    }

    private function serviceId(): string
    {
        return (string) $this->serviceManifestData()['id'];
    }

    /** @return array<string, mixed> */
    private function serviceManifestData(): array
    {
        return json_decode((string) file_get_contents($this->app->basePath('service.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    private function workspaceRoot(): string
    {
        return dirname($this->app->basePath(), 2);
    }
}
