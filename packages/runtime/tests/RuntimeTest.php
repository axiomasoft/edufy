<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Runtime\Auth\PrincipalGuard;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\Database\ConnectionHygiene;
use Edufy\Runtime\Service;
use Edufy\Runtime\ServiceIdentity;
use Edufy\Runtime\UnavailableAction;
use Edufy\Runtime\UnavailableCommand;
use Illuminate\Container\Container;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use InvalidArgumentException;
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
        foreach (['CACHE_PREFIX', 'APP_KEY', 'APP_DEBUG', 'APP_ENV'] as $env) {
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

    public function test_principal_guard_fails_closed_until_identity_protocol(): void
    {
        $app = $this->app();
        $guard = new PrincipalGuard($app->make(PrincipalResolver::class));
        try {
            $guard->check();
            self::fail('expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $e) {
            self::assertSame('identity.principal.validate', $e->operation);
            self::assertSame('B2_protocol_pending', $e->reason);
        }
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
        yield 'event bus publish' => [\Edufy\Kernel\Events\EventBus::class, 'publish', [], 'runtime.events.publish'];
        yield 'event registry all' => [\Edufy\Kernel\Events\EventRegistry::class, 'all', [], 'runtime.events.register'];
        yield 'event registry definition' => [\Edufy\Kernel\Events\EventRegistry::class, 'definition', ['x', 1], 'runtime.events.register'];
        yield 'event registry subscriber' => [\Edufy\Kernel\Events\EventRegistry::class, 'subscriber', ['k'], 'runtime.events.register'];
        yield 'audit write' => [\Edufy\Kernel\Audit\AuditPort::class, 'write', [], 'runtime.audit.record'];
        yield 'audit sensitive read' => [\Edufy\Kernel\Audit\AuditPort::class, 'sensitiveRead', [], 'runtime.audit.record'];
        yield 'audit find' => [\Edufy\Kernel\Audit\AuditPort::class, 'find', [], 'runtime.audit.record'];
    }

    /**
     * Review F2: a use case that injects a kernel port gets a named fail-closed adapter, never a raw
     * BindingResolutionException; the adapter throws before it reads the callback / touches SQL.
     *
     * @param  class-string  $port
     * @param  list<mixed>  $args
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('kernelPorts')]
    public function test_kernel_ports_default_to_fail_closed_adapters(string $port, string $method, array $args, string $operation): void
    {
        $app = $this->app();
        $args = match ($port.'::'.$method) {
            \Edufy\Kernel\Events\EventBus::class.'::publish' => [$this->createStub(\Edufy\Kernel\Events\DomainEvent::class)],
            \Edufy\Kernel\Events\EventRegistry::class.'::validate' => [$this->createStub(\Edufy\Kernel\Events\DomainEvent::class)],
            \Edufy\Kernel\Audit\AuditPort::class.'::write' => [new \Edufy\Kernel\Audit\AuditRecord(action: 'x')],
            \Edufy\Kernel\Audit\AuditPort::class.'::sensitiveRead' => [new \Edufy\Kernel\Audit\AuditRecord(action: 'x'), static fn (): never => throw new RuntimeException('read must not run')],
            \Edufy\Kernel\Audit\AuditPort::class.'::find' => [new \Edufy\Kernel\Audit\AuditKey(1, new \DateTimeImmutable)],
            default => $args,
        };
        try {
            $app->make($port)->{$method}(...$args);
            self::fail('expected CapabilityUnavailable');
        } catch (CapabilityUnavailable $e) {
            self::assertSame($operation, $e->operation);
            self::assertSame('pending:B1.1', $e->reason);
        }
    }

    public function test_a_service_binding_wins_over_the_fail_closed_default(): void
    {
        $own = new class implements \Edufy\Kernel\Events\EventBus
        {
            public function publish(\Edufy\Kernel\Events\DomainEvent $event): void {}
        };
        $app = Service::configure(basePath: $this->base, id: 'demo')->create();
        $app->singleton(\Edufy\Kernel\Events\EventBus::class, static fn () => $own);
        $app->make(HttpKernel::class)->bootstrap();
        self::assertSame($own, $app->make(\Edufy\Kernel\Events\EventBus::class));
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
