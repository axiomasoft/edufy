<?php

declare(strict_types=1);

namespace Edufy\Runtime\Tests;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Service;
use Edufy\Runtime\Tenancy\EdufyHierarchy;
use Edufy\Runtime\Tenancy\EdufyHierarchyContext;
use Edufy\Runtime\Tenancy\EdufyHierarchyExtensionDecoder as Decoder;
use Edufy\Runtime\Tenancy\EdufyScopedContextResolver;
use Edufy\Runtime\Tenancy\EdufyTenantContextFacility;
use Edufy\Runtime\Tenancy\HierarchyContextMissingException;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\PostgresConnection;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\ContextRestoreFailed;
use Tenant\Exceptions\Runtime\RuntimePoisoned;
use Tenant\Exceptions\TenantFailure;
use Tenant\Internal\Runtime\ParticipantFrameState;
use Tenant\Internal\Runtime\TransitionContext;
use Tenant\Laravel\Queue\QueueRegistry;

final class EdufyTenantContextFacilityTest extends TestCase
{
    use BootsRuntimeApp;

    private const A = '01920000-0000-7000-8000-0000000000a1';

    private const B = '01920000-0000-4000-9000-0000000000b2';

    public function test_legacy_run_for_restores_the_caller_after_clear_and_exception(): void
    {
        $keys = new TenantContextResolver;
        $outer = new TenantKey('school', self::A);
        $keys->push($outer);
        try {
            $keys->runFor(TenantKey::platform(), function () use ($keys): never {
                self::assertTrue($keys->isPlatform());
                $keys->clear();
                throw new RuntimeException('operation failed');
            });
        } catch (RuntimeException $e) {
            self::assertSame('operation failed', $e->getMessage());
        }
        self::assertSame($outer, $keys->key());
        $keys->pop();
        $this->expectException(\UnderflowException::class);
        $this->expectExceptionMessage('tenant_context_stack_empty');
        $keys->pop();
    }

    public function test_outermost_sdk_frame_restores_the_surrounding_legacy_school(): void
    {
        $app = $this->app();
        $runtime = $app->make(TenantRuntime::class);
        $keys = $app->make(TenantContextResolver::class);
        $school = new TenantKey('school', self::A);
        $keys->runFor($school, function () use ($school, $keys, $runtime): void {
            $runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('test:restore'),
                fn () => self::assertTrue($keys->isPlatform()));
            self::assertSame($school, $keys->key());
            self::assertSame(1, $keys->depth());
            self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        });
        self::assertSame(0, $keys->depth());
    }

    public static function invalidIdentities(): iterable
    {
        yield ['region', self::A];
        yield ['network', self::A];
        yield ['platform', 'installation'];
        yield ['school', '01920000-0000-1000-8000-0000000000a1'];
        yield ['ministry', str_repeat('-', 36)];
    }

    #[DataProvider('invalidIdentities')]
    public function test_invalid_identities_are_denied_before_entry(string $namespace, string $id): void
    {
        $app = $this->app();
        $runtime = $app->make(TenantRuntime::class);
        try {
            $runtime->enter(Selection::single(new IsolationIdentity($namespace, $id)), new Purpose('test:frame'));
            self::fail('Unexpected identity accepted.');
        } catch (TenantFailure $failure) {
            self::assertSame('denied', $failure->reason());
        }
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
    }

    public static function failedCleanup(): iterable
    {
        yield [true, 'edufy_open_transaction_on_tenant_restore'];
        yield [false, 'reset failure'];
    }

    #[DataProvider('failedCleanup')]
    public function test_cleanup_failure_poisons_the_next_entry(bool $leaveOpen, string $message): void
    {
        $app = $this->app();
        $db = $app->make(DatabaseManager::class);
        // Inject at the connection boundary. The PG suite also exercises both paths on a live session.
        $db->extend('probe', static fn () => new PostgresConnection(new \PDO('sqlite::memory:'), 'probe', '', ['driver' => 'pgsql']));
        $app['config']->set('database.connections.probe', ['driver' => 'probe']);
        $connection = $db->connection('probe');
        $runtime = $app->make(TenantRuntime::class);
        $central = Selection::central(new ProfileRef('laravel-scoped', 1));
        $purpose = new Purpose('test:restore');
        $token = $runtime->enter($central, $purpose);
        if ($leaveOpen) {
            $connection->beginTransaction();
        } else {
            $connection->beforeExecuting(static function (string $sql): void {
                if (str_starts_with($sql, 'RESET ALL')) {
                    throw new RuntimeException('reset failure');
                }
            });
        }
        try {
            $runtime->restore($token);
            self::fail('Dirty restore was accepted.');
        } catch (ContextRestoreFailed $error) {
            self::assertSame($message, $error->getPrevious()?->getMessage());
        } finally {
            if ($leaveOpen) {
                $connection->rollBack();
            }
        }
        $this->expectException(RuntimePoisoned::class);
        $runtime->enter($central, $purpose);
    }

    public function test_namespaces_and_separate_host_projections(): void
    {
        $app = $this->app();
        $runtime = $app->make(TenantRuntime::class);
        $resolver = $app->make(TenantContextResolver::class);
        self::assertSame($resolver, $app->make(TenantContext::class));
        self::assertSame(['school', 'ministry', 'club', 'person', 'platform'], TenantKey::TYPES);
        $profile = new ProfileRef('laravel-scoped', 1);
        foreach (EdufyScopedContextResolver::namespaces() as $namespace) {
            $selection = Selection::tenant(new IsolationIdentity($namespace, self::A), $profile);
            $runtime->run($selection, new Purpose('test:frame'), function () use ($resolver, $namespace): void {
                self::assertSame($namespace, $resolver->key()->type);
                self::assertSame(self::A, $resolver->key()->id);
                self::assertSame("$namespace:".self::A, EdufyScopedContextResolver::toDomainTenantRef($resolver->key()));
                self::assertSame(self::A, EdufyScopedContextResolver::toVaulterHostUuid($resolver->key(), self::B));
            });
            self::assertSame(0, $resolver->depth());
        }
        self::assertSame('platform:installation', EdufyScopedContextResolver::toDomainTenantRef(TenantKey::platform()));
        self::assertSame(self::B, EdufyScopedContextResolver::toVaulterHostUuid(TenantKey::platform(), self::B));
        $this->expectException(\InvalidArgumentException::class);
        EdufyScopedContextResolver::toVaulterHostUuid(TenantKey::platform(), 'platform:installation');
    }

    public function test_lifo_restores_hierarchy_and_exact_outer_key(): void
    {
        $app = $this->app();
        $runtime = $app->make(TenantRuntime::class);
        $keys = $app->make(TenantContextResolver::class);
        $hierarchies = $app->make(EdufyHierarchyContext::class);
        $purpose = new Purpose('test:frame');
        $profile = new ProfileRef('laravel-scoped', 1);
        $a = Selection::tenant(new IsolationIdentity('school', self::A), $profile, [new ExtensionRef(Decoder::type(), 1, true, ['schoolId' => self::A])]);
        $b = Selection::single(new IsolationIdentity('school', self::B), [new ExtensionRef(Decoder::type(), 1, true, ['regionId' => self::A, 'networkId' => self::B])]);
        $outer = $runtime->enter($a, $purpose);
        $outerHierarchy = $hierarchies->current();
        self::assertSame(self::A, $outerHierarchy->get('school_id'));
        $central = $runtime->enter(Selection::central($profile), $purpose);
        self::assertTrue($keys->isPlatform());
        self::assertNull($hierarchies->currentOrNull());
        $inner = $runtime->enter($b, $purpose);
        self::assertSame(3, $keys->depth());
        self::assertSame(self::B, $keys->key()->id);
        self::assertSame(['region_id' => self::A, 'network_id' => self::B], $hierarchies->toWireArray());
        $runtime->restore($inner);
        self::assertTrue($keys->isPlatform());
        self::assertNull($hierarchies->currentOrNull());
        $runtime->restore($central);
        self::assertSame(self::A, $keys->key()->id);
        self::assertSame($outerHierarchy, $hierarchies->current());
        $runtime->restore($outer);
        self::assertNull($keys->currentOrNull());
        self::assertNull($hierarchies->currentOrNull());
        $this->expectException(HierarchyContextMissingException::class);
        $hierarchies->current();
    }

    public function test_preexisting_empty_container_survives_a_central_frame(): void
    {
        $app = $this->app();
        $hierarchies = $app->make(EdufyHierarchyContext::class);
        $empty = new EdufyHierarchy([]);
        $hierarchies->set($empty);
        $runtime = $app->make(TenantRuntime::class);
        $runtime->run(Selection::central(new ProfileRef('laravel-scoped', 1)), new Purpose('test:frame'),
            fn () => self::assertNull($hierarchies->currentOrNull()));
        self::assertSame($empty, $hierarchies->current());
    }

    public function test_partial_activation_compensates_only_the_completed_step(): void
    {
        $keys = new TenantContextResolver;
        $hierarchies = new class extends EdufyHierarchyContext
        {
            public function set(?EdufyHierarchy $hierarchy): void
            {
                throw new RuntimeException('injected hierarchy failure');
            }
        };
        $facility = new EdufyTenantContextFacility($keys, $hierarchies, $this->app()->make(DatabaseManager::class));
        $phase = new TransitionContext(ContextState::central(), new FacetBindings([]));
        $previous = new TransitionContext(ContextState::missing(), new FacetBindings([]));
        $state = new ParticipantFrameState;
        $facility->prepare($phase, $state);
        try {
            $facility->activate($phase, $state);
            self::fail('Expected partial activation failure.');
        } catch (RuntimeException $e) {
            self::assertSame('injected hierarchy failure', $e->getMessage());
        }
        self::assertTrue($state->get('pushed_key'));
        self::assertFalse($state->get('set_hierarchy'));
        self::assertSame(1, $keys->depth());
        $facility->restore($previous, $state);
        $facility->verify($previous, $state);
        self::assertSame(0, $keys->depth());
        self::assertNull($hierarchies->currentOrNull());
    }

    public static function drift(): iterable
    {
        yield ['depth'];
        yield ['key'];
        yield ['hierarchy'];
    }

    #[DataProvider('drift')]
    public function test_restore_verification_rejects_drift(string $drift): void
    {
        $app = $this->app();
        $keys = $app->make(TenantContextResolver::class);
        $keys->push(TenantKey::platform());
        $phase = new TransitionContext(ContextState::central(), new FacetBindings([]));
        $facility = $app->make(EdufyTenantContextFacility::class);
        $state = new ParticipantFrameState;
        $facility->prepare($phase, $state);
        $facility->activate($phase, $state);
        $facility->restore($phase, $state);
        if ($drift === 'key') {
            $keys->pop();
            $keys->push(new TenantKey('school', self::A));
        } elseif ($drift === 'depth') {
            $keys->push(TenantKey::platform());
        } else {
            $app->make(EdufyHierarchyContext::class)->set(new EdufyHierarchy([]));
        }
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('edufy_tenant_restore_verification_failed');
        $facility->verify($phase, $state);
    }

    public function test_wire_round_trip_and_queue_dictionary(): void
    {
        $refs = ['schoolId' => self::A, 'ministryId' => self::B, 'regionId' => self::A, 'networkId' => self::B,
            'portalId' => 'local.portal-1', 'ownershipKind' => 'private', 'billingMode' => 'self_pay', 'serviceContext' => 'school_lesson'];
        $wire = ['school_id' => self::A, 'ministry_id' => self::B, 'region_id' => self::A, 'network_id' => self::B,
            'portal_id' => 'local.portal-1', 'ownership_kind' => 'private', 'billing_mode' => 'self_pay', 'service_context' => 'school_lesson'];
        $app = $this->app();
        self::assertSame(array_keys($refs), $app->make(QueueRegistry::class)->extensions[Decoder::type()]['refs']);
        self::assertSame($refs, Decoder::fromWireSnakeCase($wire));
        $selection = Selection::tenant(new IsolationIdentity('ministry', self::B), new ProfileRef('laravel-scoped', 1),
            [new ExtensionRef(Decoder::type(), 1, true, $refs)]);
        $app->make(TenantRuntime::class)->run($selection, new Purpose('test:wire'), function () use ($app, $wire): void {
            self::assertSame($wire, $app->make(EdufyHierarchyContext::class)->toWireArray());
        });
    }

    public static function invalidRefs(): iterable
    {
        yield ['schoolNetworkId', self::B];
        yield ['other', 'value'];
        yield ['regionId', str_repeat('-', 36)];
        yield ['schoolId', self::B];
        yield ['portalId', str_repeat('a', 65)];
        yield ['ownershipKind', 'unknown'];
        yield ['billingMode', 'unknown'];
        yield ['serviceContext', 'unknown'];
    }

    #[DataProvider('invalidRefs')]
    public function test_invalid_ref_is_rejected_without_leaking_frame(string $key, string $value): void
    {
        $app = $this->app();
        $runtime = $app->make(TenantRuntime::class);
        try {
            $runtime->enter(Selection::single(new IsolationIdentity('school', self::A), [new ExtensionRef(Decoder::type(), 1, true, [$key => $value])]), new Purpose('test:bad-ref'));
            self::fail('Expected extension rejection.');
        } catch (TenantFailure $e) {
            self::assertSame('unsupported_extension', $e->reason());
        }
        self::assertSame(ContextKind::Missing, $runtime->current()->kind);
        self::assertNull($app->make(EdufyHierarchyContext::class)->currentOrNull());
        self::assertSame(0, $app->make(TenantContextResolver::class)->depth());
    }

    #[WithEnvironmentVariable('TENANT_QUEUE_SIGNING_KEY', 'short')]
    public function test_production_requires_a_dedicated_signing_key(): void
    {
        $app = Service::configure($this->base, 'demo')->create();
        $app->afterBootstrapping(LoadConfiguration::class, fn () => $app->instance('env', 'production'));
        $original = $_SERVER['TENANT_QUEUE_SIGNING_KEY'] ?? null;
        unset($_SERVER['TENANT_QUEUE_SIGNING_KEY']);
        try {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('edufy_tenant_queue_signing_key_required');
            $app->make(Kernel::class)->bootstrap();
        } finally {
            if ($original !== null) {
                $_SERVER['TENANT_QUEUE_SIGNING_KEY'] = $original;
            }
        }
    }

    public static function forbiddenConfig(): iterable
    {
        yield ['tenant.facilities.database', true];
        yield ['tenant.runtime_profile', 'laravel-pg-database'];
    }

    #[DataProvider('forbiddenConfig')]
    public function test_s1_refuses_database_switching_before_runtime_resolution(string $key, mixed $value): void
    {
        $app = Service::configure($this->base, 'demo')->create();
        $app->afterBootstrapping(LoadConfiguration::class, fn () => $app['config']->set($key, $value));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('edufy_forbids_tenant_database_switching');
        $app->make(Kernel::class)->bootstrap();
    }
}
