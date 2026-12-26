<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Runtime\Http\TenantHttpKernelBoundary;
use Edufy\Runtime\Service;
use Edufy\Runtime\Tenancy\EdufyHierarchyContext;
use Edufy\Runtime\Tenancy\EdufyHierarchyExtensionDecoder as Decoder;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextReference;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Queue\ContextDispatcher;
use Tenant\Laravel\Queue\ScalarJob;

final class TenantHttpAndQueueBoundaryTest extends TestCase
{
    use BootsRuntimeApp;

    private const A = '01920000-0000-7000-8000-0000000000a1';

    private const B = '01920000-0000-7000-8000-0000000000b2';

    private function assertClean(Application $app): void
    {
        self::assertSame(ContextKind::Missing, $app->make(TenantRuntime::class)->current()->kind);
        self::assertSame(0, $app->make(TenantContextResolver::class)->depth());
        self::assertNull($app->make(EdufyHierarchyContext::class)->currentOrNull());
    }

    public function test_requests_and_stream_execute_and_terminate_inside_their_own_frame(): void
    {
        $app = $this->app();
        $boundary = $app->make(TenantHttpKernelBoundary::class);
        $keys = $app->make(TenantContextResolver::class);
        $hierarchy = $app->make(EdufyHierarchyContext::class);
        $profile = new ProfileRef('laravel-scoped', 1);
        $app['router']->get('/central', function () use ($app, $keys, $hierarchy) {
            self::assertTrue($keys->isPlatform());
            self::assertNull($hierarchy->currentOrNull());
            self::assertNull($app['cache']->store('central')->get('shared'));

            return 'central';
        });
        $untrusted = Request::create('/central', server: ['HTTP_X_TENANT_ID' => self::A, 'HTTP_X_SCHOOL_ID' => self::A]);
        self::assertSame('central', $boundary->handle($untrusted)->getContent());
        $this->assertClean($app);

        // In this host fixture each pre-admitted request object carries a server-side selection.
        $selections = new \WeakMap;
        $app->instance(TenantHttpKernelBoundary::REQUEST_SELECTION_RESOLVER, static fn (Request $r): Selection => $selections[$r] ?? throw new TenantFailure('denied'));
        $firstReached = false;
        $app['router']->get('/first', function () use ($app, $keys, $hierarchy, &$firstReached): never {
            self::assertSame(self::A, $keys->key()->id);
            self::assertSame('first', $hierarchy->get('portal_id'));
            $app['cache.store']->put('shared', 'A');
            self::assertSame('A', $app['cache']->get('shared'));
            $firstReached = true;
            throw new RuntimeException('first request failed');
        });
        $app['router']->get('/second', function () use ($app, $keys, $hierarchy) {
            self::assertSame(self::B, $keys->key()->id);
            self::assertNull($hierarchy->currentOrNull());
            self::assertNull($app['cache.store']->get('shared'));

            return 'second';
        });
        $app['router']->get('/region', function () use ($keys, $hierarchy) {
            self::assertSame('ministry', $keys->key()->type);
            self::assertSame(['region_id' => self::B, 'network_id' => self::A, 'billing_mode' => 'self_pay'], $hierarchy->toWireArray());

            return new StreamedResponse(static function () use ($keys): void {
                echo $keys->key()->id;
            });
        });
        $terminated = [];
        $app->terminating(static function () use (&$terminated, $keys): void {
            $terminated[] = $keys->key()->id;
        });
        $a = Request::create('/first');
        $selections[$a] = Selection::tenant(new IsolationIdentity('school', self::A), $profile, [new ExtensionRef(Decoder::type(), 1, true, ['portalId' => 'first'])]);
        self::assertSame(500, $boundary->handle($a)->getStatusCode());
        self::assertTrue($firstReached);
        $this->assertClean($app);
        $b = Request::create('/second');
        $selections[$b] = Selection::tenant(new IsolationIdentity('school', self::B), $profile);
        self::assertSame('second', $boundary->handle($b)->getContent());
        $this->assertClean($app);
        $regional = Request::create('/region');
        $selections[$regional] = Selection::single(new IsolationIdentity('ministry', self::B), [
            new ExtensionRef(Decoder::type(), 1, true, ['regionId' => self::B, 'networkId' => self::A, 'billingMode' => 'self_pay']),
        ]);
        ob_start();
        try {
            $app->handleRequest($regional);
        } finally {
            $output = ob_get_clean();
        }
        self::assertSame(self::B, $output);
        $this->assertClean($app);
        $central = Request::create('/central');
        $selections[$central] = Selection::central($profile);
        self::assertSame('central', $boundary->handle($central)->getContent());
        self::assertSame([self::A, self::B, self::B, null], $terminated);
        $this->assertClean($app);
        $this->expectException(TenantFailure::class);
        $boundary->handle(Request::create('/second'));
    }

    public static function queueConnections(): iterable
    {
        yield ['sync'];
        yield ['database'];
    }

    #[DataProvider('queueConnections')]
    public function test_signed_jobs_activate_before_handling_and_restore_after_failure(string $connection): void
    {
        // The sqlite broker belongs to this schema-less host fixture.
        file_put_contents($this->base.'/service.json', json_encode(['db' => ['schema' => null]], JSON_THROW_ON_ERROR));
        $app = Service::configure($this->base, 'demo')->create();
        $app->afterBootstrapping(LoadConfiguration::class, static function () use ($app): void {
            $app['config']->set('tenant.central_connection', 'sqlite');
            $app['config']->set('database.connections.sqlite.database', ':memory:');
        });
        $observed = [];
        $app->instance('edufy.queue.handlers', ['test:handler' => [
            'producer' => 'test:producer', 'purposes' => ['test:queue'], 'extensions' => [Decoder::type().'/1'],
            'admit' => static function (array $data) use ($app): void {
                self::assertSame($data['expected'], $app->make(TenantContextResolver::class)->key()->id);
            },
            'handle' => static function (array $data) use ($app, &$observed): void {
                $observed[] = 'handle:'.$app->make(TenantContextResolver::class)->key()->id;
                $hierarchy = $app->make(EdufyHierarchyContext::class);
                self::assertNull($app['cache']->get('shared'));
                if ($data['expected'] === self::A) {
                    self::assertSame(self::B, $hierarchy->get('network_id'));
                    self::assertSame('self_pay', $hierarchy->get('billing_mode'));
                    $app['cache']->put('shared', 'A');
                    throw new RuntimeException('first job failed');
                }
                self::assertNull($hierarchy->currentOrNull());
            },
            'failed' => static function () use ($app, &$observed): void {
                $observed[] = 'failed:'.$app->make(TenantContextResolver::class)->key()->id;
            },
        ]]);
        $app->make(Kernel::class)->bootstrap();
        $app['events']->listen(JobProcessing::class, static function () use ($app, &$observed): void {
            $observed[] = 'processing:'.$app->make(TenantContextResolver::class)->key()->id;
        });
        if ($connection === 'database') {
            $app['db']->connection('sqlite')->statement('create table jobs (id integer primary key, queue text, payload text, attempts integer, reserved_at integer, available_at integer, created_at integer)');
        }
        $dispatcher = $app->make(ContextDispatcher::class);
        foreach ([self::A, self::B] as $id) {
            $refs = ['schoolId' => $id, 'ministryId' => self::B, 'regionId' => self::B, 'networkId' => self::B,
                'portalId' => 'demo', 'ownershipKind' => 'private', 'billingMode' => 'self_pay', 'serviceContext' => 'school_lesson'];
            $reference = new ContextReference(['schema' => 'tenant.context/1', 'mode' => 'tenant', 'namespace' => 'school',
                'isolationId' => $id, 'profileId' => 'laravel-scoped', 'profileVersion' => 1, 'resourceRef' => 'edufy:scoped',
                'incarnation' => '1', 'routeRevision' => '1',
                'extensions' => $id === self::A ? [['type' => Decoder::type(), 'version' => 1, 'required' => true, 'refs' => $refs]] : []]);
            $intent = $dispatcher->freezeTenant($reference, new Purpose('test:queue'));
            try {
                $dispatcher->enqueue($intent, new ScalarJob('test:producer', 'test:handler', ['expected' => $id], $connection));
                if ($connection === 'database') {
                    $job = $app['queue']->connection($connection)->pop('default');
                    self::assertNotNull($job);
                    $app['queue.worker']->process($connection, $job, new WorkerOptions(maxTries: 1));
                }
                self::assertSame(self::B, $id);
            } catch (RuntimeException $e) {
                self::assertSame('first job failed', $e->getMessage());
                self::assertSame(self::A, $id);
            }
            if ($connection === 'sync') {
                $this->assertClean($app);
            } else {
                self::assertSame(ContextKind::Central, $app->make(TenantRuntime::class)->current()->kind);
                self::assertTrue($app->make(TenantContextResolver::class)->isPlatform());
                self::assertNull($app->make(EdufyHierarchyContext::class)->currentOrNull());
            }
        }
        self::assertSame(['processing:'.self::A, 'handle:'.self::A, 'failed:'.self::A, 'processing:'.self::B, 'handle:'.self::B], $observed);
    }
}
