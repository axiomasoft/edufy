<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Audit\AuditRecord;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\OwnerFrameSqlExemption;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlCarrierRule;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Edufy\Runtime\Auth\PrincipalGuard;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Database\ConnectionHygiene;
use Edufy\Runtime\Service;
use Edufy\Runtime\ServiceIdentity;
use Edufy\Runtime\StateMachine\NamedStateMachine;
use Edufy\Runtime\UnavailableAction;
use Edufy\Runtime\UnavailableCommand;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\HttpFoundation\Response;

final class RuntimeTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $run = getenv('TEST_RUN_ID');
        if (! is_string($run) || preg_match('/^[a-z0-9][a-z0-9_]{2,40}$/D', $run) !== 1) {
            self::fail('TEST_RUN_ID (^[a-z0-9][a-z0-9_]{2,40}$) is required: runtime tests write only to a run-owned temp dir.');
        }
        $this->base = sys_get_temp_dir().'/edufy-runtime-'.$run.'/'.bin2hex(random_bytes(4));
        foreach (['bootstrap/cache', 'storage/framework/cache', 'storage/framework/views', 'storage/logs'] as $dir) {
            mkdir($this->base.'/'.$dir, 0o755, true);
        }
        putenv('APP_KEY=base64:'.base64_encode(str_repeat('k', 32)));
        putenv('APP_DEBUG=false');
        putenv('APP_ENV=testing');
    }

    protected function tearDown(): void
    {
        foreach (['CACHE_PREFIX', 'APP_KEY', 'APP_DEBUG', 'APP_ENV', 'TRUSTED_PROXY'] as $env) {
            putenv($env);
        }
        HandleExceptions::flushState($this);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        $this->rmTree(dirname($this->base));
    }

    private function app(string $id = 'demo', ?callable $routes = null): Application
    {
        $app = Service::configure(basePath: $this->base, id: $id)->create();
        $app->make(HttpKernel::class)->bootstrap();
        if ($routes !== null) {
            $routes();
            $app['router']->getRoutes()->refreshNameLookups();
        }

        return $app;
    }

    private function get(Application $app, string $uri, string $method = 'GET'): Response
    {
        return $app->make(HttpKernel::class)->handle(Request::create($uri, $method, server: ['HTTP_ACCEPT' => 'text/html']));
    }

    public function test_health_endpoint_reports_service(): void
    {
        $response = $this->get($this->app('government'), '/up');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['status' => 'up', 'service' => 'government'], json_decode((string) $response->getContent(), true));
    }

    public function test_service_prefixed_defaults_and_env_override(): void
    {
        putenv('CACHE_PREFIX=custom_');
        $app = $this->app('journal');
        self::assertSame('journal', $app['config']->get('app.name'));
        self::assertSame('custom_', $app['config']->get('cache.prefix'));
        self::assertSame('journal', $app['config']->get('database.connections.pgsql.search_path'));
        self::assertSame('journal_session', $app['config']->get('session.cookie'));
        self::assertSame('journal_redis_', $app['config']->get('database.redis.options.prefix'));
        self::assertFalse($app->bound('events.discovered'));
    }

    public function test_schema_comes_from_service_manifest_and_framework_migrations_follow_it(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'public', 'db' => ['schema' => 'public_portal']]));
        $app = $this->app('public');
        self::assertSame('public_portal', $app['config']->get('database.connections.pgsql.search_path'));
        putenv('DB_SCHEMA=override_schema');
        try {
            self::assertSame('override_schema', $this->app('public')['config']->get('database.connections.pgsql.search_path'));
        } finally {
            putenv('DB_SCHEMA');
        }
        $paths = $app->make('migrator')->paths();
        self::assertCount(1, $paths);
        self::assertFileExists($paths[0].'/0001_01_01_000001_create_cache_table.php');
    }

    public function test_service_without_schema_gets_no_migrations(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'admin', 'db' => ['schema' => null]]));
        $app = $this->app('admin');
        self::assertSame([], $app->make('migrator')->paths());
    }

    public function test_worker_resets_open_pgsql_sessions_before_each_job_and_skips_other_connections(): void
    {
        $app = $this->app('school');
        self::assertTrue($app['events']->hasListeners(JobProcessing::class));
        // Without an open pgsql session nothing is touched (the PostgreSQL behaviour itself is proven under a real
        // runtime LOGIN by tools/tests/db-connection-hygiene.php in tools/tests/db-clean-install.sh, C9).
        $app['config']->set('database.connections.hygiene_probe', ['driver' => 'sqlite', 'database' => ':memory:']);
        $db = $app->make(DatabaseManager::class);
        $db->connection('hygiene_probe')->select('select 1');
        self::assertSame([], ConnectionHygiene::resetAll($db));
    }

    public function test_unavailable_action_renders_503_envelope(): void
    {
        $app = $this->app('demo', static function (): void {
            Route::post('/pending', UnavailableAction::class)->defaults('capability', ['operation' => 'demo.pending', 'owner' => 'demo', 'reason' => 'implementation_pending']);
        });
        $response = $this->get($app, '/pending', 'POST');
        self::assertSame(503, $response->getStatusCode());
        self::assertSame(['error' => ['code' => 'capability_unavailable', 'operation' => 'demo.pending', 'owner' => 'demo', 'reason' => 'implementation_pending']], json_decode((string) $response->getContent(), true));
    }

    public function test_errors_render_as_json_without_debug_details(): void
    {
        $app = $this->app('demo', static function (): void {
            Route::get('/boom', static fn () => throw new RuntimeException('secret-detail'));
            Route::post('/bad-capability', UnavailableAction::class);
        });
        foreach ([['/boom', 'GET'], ['/bad-capability', 'POST']] as [$uri, $method]) {
            $response = $this->get($app, $uri, $method);
            self::assertSame(500, $response->getStatusCode());
            self::assertSame('application/json', $response->headers->get('Content-Type'));
            self::assertStringNotContainsString('secret-detail', (string) $response->getContent());
        }
        $missing = $this->get($app, '/missing');
        self::assertSame(404, $missing->getStatusCode());
        self::assertSame('application/json', $missing->headers->get('Content-Type'));
    }

    public function test_principal_guard_fails_closed_when_identity_is_unreachable(): void
    {
        $app = $this->app();
        $guard = new PrincipalGuard($app->make(PrincipalResolver::class));
        try {
            $guard->check();
            self::fail('expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('identity.principal.validate', $e->operation);
            self::assertSame('identity', $e->owner);
            self::assertSame('identity_unreachable', $e->reason);
        }
        self::assertFalse($guard->hasUser());
    }

    public function test_unavailable_command_fails_with_capability(): void
    {
        $app = $this->app();
        $command = new UnavailableCommand('demo:pending', 'demo.pending', 'demo');
        $command->setLaravel($app);
        $this->expectException(CapabilityUnavailable::class);
        $command->run(new ArrayInput([]), new BufferedOutput);
    }

    public function test_console_kernel_boots_without_discovery(): void
    {
        $app = $this->app();
        self::assertSame(0, $app->make(ConsoleKernel::class)->call('list'));
    }

    public function test_service_identity_is_validated(): void
    {
        self::assertSame('ai_core', (new ServiceIdentity('ai_core'))->id);
        $this->expectException(InvalidArgumentException::class);
        new ServiceIdentity('Bad-Id');
    }

    /** @return iterable<string, array{0: class-string, 1: string, 2: list<mixed>, 3: string}> */
    public static function kernelPorts(): iterable
    {
        yield 'event bus publish' => [EventBus::class, 'publish', [], 'runtime.events.publish'];
        yield 'event registry all' => [EventRegistry::class, 'all', [], 'runtime.events.register'];
        yield 'event registry definition' => [EventRegistry::class, 'definition', ['x', 1], 'runtime.events.register'];
        yield 'event registry subscriber' => [EventRegistry::class, 'subscriber', ['k'], 'runtime.events.register'];
        yield 'audit write' => [AuditPort::class, 'write', [], 'runtime.audit.record'];
        yield 'audit sensitive read' => [AuditPort::class, 'sensitiveRead', [], 'runtime.audit.record'];
        yield 'audit find' => [AuditPort::class, 'find', [], 'runtime.audit.record'];
    }

    /**
     * Review F2: a use case that injects a kernel port gets a named fail-closed adapter, never a raw
     * BindingResolutionException; the adapter throws before it reads the callback / touches SQL.
     *
     * @param  class-string  $port
     * @param  list<mixed>  $args
     */
    #[DataProvider('kernelPorts')]
    public function test_kernel_ports_default_to_fail_closed_adapters(string $port, string $method, array $args, string $operation): void
    {
        $app = $this->app();
        $args = match ($port.'::'.$method) {
            EventBus::class.'::publish' => [$this->createStub(DomainEvent::class)],
            EventRegistry::class.'::validate' => [$this->createStub(DomainEvent::class)],
            AuditPort::class.'::write' => [new AuditRecord(action: 'x')],
            AuditPort::class.'::sensitiveRead' => [new AuditRecord(action: 'x'), static fn (): never => throw new RuntimeException('read must not run')],
            AuditPort::class.'::find' => [new AuditKey(1, new \DateTimeImmutable)],
            default => $args,
        };
        try {
            $app->make($port)->{$method}(...$args);
            self::fail('expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $e) {
            self::assertSame($operation, $e->operation);
            self::assertSame('owner_binding_unconfigured', $e->reason);
        }
    }

    public function test_a_service_binding_wins_over_the_fail_closed_default(): void
    {
        $own = new class implements EventBus
        {
            public function publish(DomainEvent $event): void {}
        };
        $app = Service::configure(basePath: $this->base, id: 'demo')->create();
        $app->singleton(EventBus::class, static fn () => $own);
        $app->make(HttpKernel::class)->bootstrap();
        self::assertSame($own, $app->make(EventBus::class));
    }

    public function test_schema_service_binds_the_named_state_machine_and_the_generic_sql_guards(): void
    {
        // Review A F1/F2, owner decisions R1/R2: chassis in every service with a schema.
        $app = $this->app('school');

        self::assertInstanceOf(NamedStateMachine::class, $app->make(StateMachinePort::class));
        self::assertTrue($app->make(TenantSqlWriteOwnerRegistry::class)->allowsFrame(NamedStateMachine::class, 'writeStatus'));
        self::assertTrue($app->make(TenantSqlWriteOwnerRegistry::class)->allowsFrame(NamedStateMachine::class, 'writeState'));
        self::assertTrue($app['events']->hasListeners(ConnectionEstablished::class));
    }

    public function test_schemaless_service_binds_the_state_machine_but_registers_no_sql_guard(): void
    {
        file_put_contents($this->base.'/service.json', json_encode(['id' => 'admin', 'db' => ['schema' => null]]));
        $app = $this->app('admin');

        self::assertInstanceOf(NamedStateMachine::class, $app->make(StateMachinePort::class));
        self::assertFalse($app['events']->hasListeners(ConnectionEstablished::class));
    }

    public function test_generic_tenant_guard_reads_owner_policies_on_the_service_connection(): void
    {
        $app = $this->app('school');
        $app['config']->set('database.connections.fx', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'search_path' => 'fx']);
        $policies = $app->make(TenantSqlCarrierPolicies::class);
        $policies->nullableSchoolScope(self::class, 'fx_shared');
        $policies->rule(new FixtureAllowRule);
        $app->make(TenantSqlOwnerExemptions::class)->register(new FixtureDetectorExemption);
        $db = $app->make(DatabaseManager::class)->connection('fx');
        foreach (['fx_carriers', 'fx_shared', 'fx_ruled'] as $table) {
            $db->statement("create table {$table} (id text primary key, school_id text)");
        }
        $carrier = fn (string $table): Model => (new FixtureCarrier)->setConnection('fx')->setTable($table);
        $schoolA = '01920000-0000-7000-8000-00000000000a';
        $schoolB = '01920000-0000-7000-8000-00000000000b';
        $denied = function (callable $statement, string $message): void {
            try {
                $statement();
                self::fail("allowed, expected: {$message}");
            } catch (LogicException $e) {
                self::assertSame($message, $e->getMessage());
            }
        };

        $app->make(TenantContext::class)->runFor(new TenantKey('school', $schoolA), function () use ($db, $carrier, $schoolA, $schoolB, $denied): void {
            $denied(fn () => $db->select('select * from "fx_carriers" where "fx_carriers"."school_id" = ?', [$schoolA]), 'Raw-доступ к школьному носителю вне allowlist запрещён.');
            $carrier('fx_carriers')->newInstance(['id' => 'a1', 'school_id' => $schoolA])->save();
            self::assertSame(1, $carrier('fx_carriers')->newQuery()->where('fx_carriers.school_id', $schoolA)->count());
            $denied(fn () => $carrier('fx_carriers')->newQuery()->count(), 'Каждый школьный SQL-носитель требует tenant-предикат.');
            $denied(fn () => $carrier('fx_carriers')->newQuery()->where('fx_carriers.school_id', $schoolB)->count(), 'Доступ к другой школе запрещён.');
            // platform-wide rows next to the school only where the owner registered the table
            $nullable = fn (string $table) => $carrier($table)->newQuery()->where(fn ($q) => $q->where($table.'.school_id', $schoolA)->orWhereNull($table.'.school_id'))->count();
            self::assertSame(0, $nullable('fx_shared'));
            $denied(fn () => $nullable('fx_carriers'), 'Неоднозначный школьный SQL требует отдельного scoped repository.');
            // an owner carrier rule decides its own table; an owner select exemption is read for its own frames
            self::assertSame([], $db->select('select * from "fx_ruled"'));
            self::assertSame([], FixtureDetector::scan($db));
        });
    }

    public function test_tenant_guard_is_suspended_only_while_this_application_runs_migrations(): void
    {
        $app = $this->app('school');
        $app['config']->set('database.connections.fx', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'search_path' => 'fx']);
        $db = $app->make(DatabaseManager::class)->connection('fx');
        $db->statement('create table fx_carriers (id text primary key, school_id text)');
        $raw = fn () => $db->update('update fx_carriers set school_id = school_id');
        $denied = function () use ($raw): void {
            try {
                $raw();
                self::fail('raw cross-school backfill outside a migration was allowed');
            } catch (LogicException) {
                self::assertTrue(true);
            }
        };

        $denied();
        $app['events']->dispatch(new MigrationsStarted('up'));
        self::assertSame(0, $raw());
        $app['events']->dispatch(new MigrationsEnded('up'));
        $denied();
    }

    public function test_tenant_guard_comes_back_after_a_failed_migration(): void
    {
        $app = $this->app('school');
        $app['config']->set('database.connections.fx', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'search_path' => 'fx']);
        $db = $app->make(DatabaseManager::class)->connection('fx');
        $db->statement('create table fx_carriers (id text primary key, school_id text)');
        $dir = $this->base.'/failing-migrations';
        mkdir($dir);
        // The backfill inside the migration is allowed (Migrator window); then the migration throws, so the
        // Migrator never fires MigrationsEnded.
        file_put_contents($dir.'/2026_10_10_000000_failing_backfill.php', <<<'PHP'
            <?php

            use Illuminate\Database\Migrations\Migration;
            use Illuminate\Support\Facades\DB;

            return new class extends Migration
            {
                public function up(): void
                {
                    DB::connection('fx')->update('update fx_carriers set school_id = school_id');
                    throw new RuntimeException('fixture migration failed');
                }
            };
            PHP);

        try {
            $app->make(ConsoleKernel::class)->call('migrate', ['--database' => 'fx', '--path' => $dir, '--realpath' => true, '--force' => true]);
            self::fail('the failing fixture migration succeeded');
        } catch (RuntimeException $e) {
            self::assertSame('fixture migration failed', $e->getMessage());
        }

        try {
            $db->update('update fx_carriers set school_id = school_id');
            self::fail('raw cross-school SQL was allowed after a failed migration');
        } catch (LogicException $e) {
            self::assertStringNotContainsString('fixture', $e->getMessage());
        }
    }

    public function test_scope_ancestry_guard_needs_a_transaction_and_one_uuid_for_registered_tables(): void
    {
        $app = $this->app('school');
        $app['config']->set('database.connections.fx', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'search_path' => 'fx']);
        $app->make(ScopeAncestryLeases::class)->register(self::class, 'fx_scopes', 'school', ['region_id']);
        $db = $app->make(DatabaseManager::class)->connection('fx');
        $db->statement('create table fx_scopes (id text primary key, region_id text, name text)');

        $db->update('update "fx_scopes" set "name" = ? where "id" = ?', ['n', 'x']);
        foreach ([fn () => $db->update('update "fx_scopes" set "region_id" = ? where "id" = ?', ['r', 'x']),
            fn () => $db->transaction(fn () => $db->update('update "fx_scopes" set "region_id" = ? where "id" = ?', ['r', 'not-a-uuid'])),
            fn () => $db->transaction(fn () => $db->update('update "fx_scopes" set "region_id" = ?', ['r']))] as $statement) {
            try {
                $statement();
                self::fail('an ancestry change without one leased UUID was allowed');
            } catch (LogicException $e) {
                self::assertStringContainsString('ancestry', $e->getMessage());
            }
        }
    }

    private function rmTree(string $path): void
    {
        if (! is_dir($path) || ! str_contains($path, '/edufy-runtime-')) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}

final class FixtureCarrier extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];
}

final class FixtureAllowRule implements TenantSqlCarrierRule
{
    public function tables(): array
    {
        return ['fx_ruled'];
    }

    public function decide(string $sql, array $bindings, string $table, array $frames, Connection $connection, TenantContext $tenant): bool
    {
        return true;
    }
}

final class FixtureDetectorExemption extends OwnerFrameSqlExemption
{
    protected function selectFramePrefixes(): array
    {
        return [FixtureDetector::class];
    }
}

final class FixtureDetector
{
    /** @return list<object> */
    public static function scan(Connection $db): array
    {
        return $db->select('select * from "fx_carriers" where "school_id" is null');
    }
}
