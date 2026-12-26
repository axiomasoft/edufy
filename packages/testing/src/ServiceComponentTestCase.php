<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceIdentity;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use Throwable;

/**
 * Component contour of one service (tools/bin/test service <s> --suite component): the whole application from
 * apps/<s>/bootstrap/app.php on the real schema and LOGIN roles of the service — the runner provisions the roles
 * (`tools/bin/db provision`), migrates the service as <schema>_migrator and connects these tests as <schema>_runtime.
 * Chassis-level assertions only (composition, role, schema, privileges, health); business behaviour belongs to the
 * module suites. Other services are reachable only through doubles, never as code.
 */
abstract class ServiceComponentTestCase extends ServiceTestCase
{
    /** @return list<string> tables explicitly revoked from the runtime role (migrations or runtime_privileges: [] in catalog). */
    private function unreadableTables(): array
    {
        $out = ['migrations'];
        $catalog = $this->app->basePath('bootstrap/catalog/data-ownership.json');
        if (! is_file($catalog)) {
            return $out;
        }
        $data = json_decode((string) file_get_contents($catalog), true, 512, JSON_THROW_ON_ERROR);
        $id = $this->serviceManifest()['id'];
        foreach ($data['objects'] ?? [] as $object) {
            if (($object['kind'] ?? '') === 'table'
                && ($object['owner_service'] ?? '') === $id
                && array_key_exists('runtime_privileges', $object)
                && $object['runtime_privileges'] === []) {
                $out[] = (string) $object['name'];
            }
        }

        return array_values(array_unique($out));
    }

    /** @return array<string, mixed> apps/<s>/service.json */
    protected function serviceManifest(): array
    {
        return json_decode((string) file_get_contents($this->app->basePath('service.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    protected function schema(): ?string
    {
        $schema = $this->serviceManifest()['db']['schema'] ?? null;

        return is_string($schema) && $schema !== '' ? $schema : null;
    }

    public function test_whole_application_registers_every_declared_provider(): void
    {
        $declared = require $this->app->basePath('bootstrap/providers.php');
        foreach ($declared as $provider) {
            self::assertNotNull($this->app->getProvider($provider), "provider {$provider} not registered");
        }
        self::assertSame($this->serviceManifest()['id'], $this->app->make(ServiceIdentity::class)->id);
    }

    public function test_modules_of_other_services_are_not_loadable(): void
    {
        $id = $this->serviceManifest()['id'];
        $workspace = dirname($this->app->basePath(), 2);
        $checked = 0;
        foreach (glob($workspace.'/modules/*/*/composer.json') ?: [] as $file) {
            $service = basename(dirname($file, 2));
            if ($service === $id) {
                continue;
            }
            $composer = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($composer['extra']['laravel']['providers'] ?? [] as $provider) {
                self::assertFalse(class_exists($provider), "{$provider} of service {$service} is loadable in {$id}");
                $checked++;
            }
        }
        self::assertGreaterThan(0, $checked, 'no foreign module providers found to check');
    }

    public function test_connects_as_the_service_runtime_role_on_its_own_schema(): void
    {
        $schema = $this->schema();
        if ($schema === null) {
            // Schema-less service (BFF): it owns no database; every connection attempt fails.
            $this->expectException(Throwable::class);
            DB::connection()->getPdo();

            return;
        }
        $row = DB::selectOne('SELECT current_user AS role, session_user AS login, current_schema() AS schema,
            (SELECT rolsuper FROM pg_roles WHERE rolname = current_user) AS superuser');
        self::assertSame($schema.'_runtime', $row->role);
        self::assertSame($schema.'_runtime', $row->login);
        self::assertSame($schema, $row->schema);
        self::assertFalse((bool) $row->superuser);
    }

    public function test_owned_tables_are_installed_and_readable_by_runtime(): void
    {
        $schema = $this->schema();
        if ($schema === null) {
            self::assertSame([], $this->ownedTables(), 'a schema-less service owns no tables');

            return;
        }
        $tables = $this->ownedTables();
        if ($tables === []) {
            // Only a service whose modules are all declared skeletons may own no installed table yet.
            $manifest = $this->serviceManifest();
            self::assertSame([], array_values(array_diff($manifest['modules'] ?? [], $manifest['skeleton_modules'] ?? [])),
                "no installed tables of {$schema} in bootstrap/catalog/data-ownership.json for non-skeleton modules");
        }
        $installed = array_column(DB::select('SELECT tablename FROM pg_tables WHERE schemaname = ?', [$schema]), 'tablename');
        self::assertNotSame([], $installed, "nothing installed in schema {$schema}");
        foreach ($tables as $table) {
            self::assertContains($table, $installed, "owned table {$schema}.{$table} is not installed");
        }
        // Every installed table (owned and framework) is readable by runtime, except revoked tables.
        // A grant probe on the raw PDO: application query guards (tenant SQL guard) are not what is tested here.
        $pdo = DB::connection()->getPdo();
        $unreadable = $this->unreadableTables();
        foreach ($installed as $table) {
            if (! in_array($table, $unreadable, true)) {
                $pdo->query('SELECT 1 FROM '.$this->ident($schema).'.'.$this->ident($table).' LIMIT 0');
            }
        }
    }

    public function test_runtime_role_cannot_change_the_schema_or_read_migrations(): void
    {
        $schema = $this->schema();
        if ($schema === null) {
            self::assertNull($schema);

            return;
        }
        foreach (['CREATE TABLE '.$this->ident($schema).'.component_probe (id int)', 'SELECT * FROM '.$this->ident($schema).'.migrations'] as $sql) {
            try {
                DB::statement($sql);
                self::fail("runtime role was allowed: {$sql}");
            } catch (QueryException $e) {
                self::assertInstanceOf(PDOException::class, $e->getPrevious());
                self::assertSame('42501', $e->getPrevious()->getCode(), $e->getMessage());
            }
        }
    }

    /**
     * Review A F1 / owner decision R1: the generic tenant SQL guard of edufy/runtime is registered on the connection of
     * EVERY service with a schema. Proven on the runner-owned school carrier (EDUFY_TEST_TENANT_PROBE, created by
     * tools/bin/test in the run database only): raw SQL is denied, scoped Eloquent of the current school passes, a
     * missing predicate or another school is denied.
     */
    public function test_tenant_sql_guard_denies_raw_and_foreign_school_sql(): void
    {
        $schema = $this->schema();
        if ($schema === null) {
            // Schema-less service (BFF): no database, so no SQL guard is registered (and nothing can reach SQL).
            $this->expectException(Throwable::class);
            DB::connection()->getPdo();

            return;
        }
        $probe = getenv('EDUFY_TEST_TENANT_PROBE');
        self::assertIsString($probe, 'EDUFY_TEST_TENANT_PROBE is not set: run through tools/bin/test service <s> --suite component');
        self::assertMatchesRegularExpression('/^[a-z_][a-z0-9_]*$/', $probe);
        $tenant = $this->app->make(TenantContext::class);
        $schoolA = (string) Str::uuid();
        $schoolB = (string) Str::uuid();
        $carrier = new class extends Model
        {
            public $timestamps = false;

            public $incrementing = false;

            protected $keyType = 'string';

            protected $guarded = [];
        };
        $carrier->setTable($probe);
        $denied = function (callable $statement, string $message = ''): void {
            try {
                $statement();
            } catch (LogicException $e) {
                if ($message !== '') {
                    self::assertSame($message, $e->getMessage());
                }

                return;
            }
            self::fail('the tenant SQL guard allowed the statement');
        };

        $tenant->runFor(new TenantKey('school', $schoolA), function () use ($probe, $carrier, $schoolA, $schoolB, $denied): void {
            $raw = 'Raw-доступ к школьному носителю вне allowlist запрещён.';
            $denied(fn () => DB::select('select * from "'.$probe.'" where "'.$probe.'"."school_id" = ?', [$schoolA]), $raw);
            $denied(fn () => DB::insert('insert into "'.$probe.'" ("id", "school_id") values (?, ?)', [(string) Str::uuid(), $schoolA]), $raw);
            $denied(fn () => DB::table($probe)->where($probe.'.school_id', $schoolA)->count(), $raw);

            $carrier->newInstance(['id' => (string) Str::uuid(), 'school_id' => $schoolA])->save();
            self::assertSame(1, $carrier->newQuery()->where($probe.'.school_id', $schoolA)->count());
            $denied(fn () => $carrier->newQuery()->count(), 'Каждый школьный SQL-носитель требует tenant-предикат.');
            $denied(fn () => $carrier->newQuery()->where($probe.'.school_id', $schoolB)->count());
            $denied(fn () => $carrier->newInstance(['id' => (string) Str::uuid(), 'school_id' => $schoolB])->save());
        });
        $tenant->clear();
        $denied(fn () => $carrier->newQuery()->where($probe.'.school_id', $schoolA)->count());
    }

    public function test_http_health_answers(): void
    {
        $response = $this->app->make(HttpKernel::class)->handle(Request::create('/up'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['status' => 'up', 'service' => $this->serviceManifest()['id']], json_decode((string) $response->getContent(), true));
    }

    /** @return list<string> installed tables owned by this service (bootstrap/catalog/data-ownership.json) */
    private function ownedTables(): array
    {
        $catalog = $this->app->basePath('bootstrap/catalog/data-ownership.json');
        if ($this->schema() === null && ! is_file($catalog)) {
            return []; // schema-less service without a data catalog
        }
        $data = json_decode((string) file_get_contents($catalog), true, 512, JSON_THROW_ON_ERROR);
        $id = $this->serviceManifest()['id'];
        $out = [];
        foreach ($data['objects'] as $object) {
            // Framework tables (owner "runtime") are installed into every service schema by edufy/runtime.
            $owned = $object['owner_service'] === $id || ($object['owner_service'] === 'runtime' && $this->schema() !== null);
            if ($object['kind'] === 'table' && $owned
                && ($object['status'] ?? '') === 'installed_per_service_schema') {
                $out[] = $object['name'];
            }
        }
        sort($out);

        return array_values(array_unique($out));
    }

    private function ident(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }
}
