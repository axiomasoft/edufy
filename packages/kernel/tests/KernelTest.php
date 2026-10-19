<?php

declare(strict_types=1);

namespace Edufy\Kernel\Tests;

use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\KernelServiceProvider;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\StateMachine\NamedStateCarrier;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\StateMachine\StateMachineSqlGuard;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

final class KernelTest extends TestCase
{
    public function test_provider_binds_every_registrar_without_legacy_runtime(): void
    {
        $app = new Application(sys_get_temp_dir());
        (new KernelServiceProvider($app))->register();

        foreach ([StateMachineRegistrar::class, LifecycleRegistrar::class, SettingsScopeRegistrar::class, AttachmentRegistrar::class,
            RetentionReaderRegistrar::class, PersonalDataSubjectResolvers::class, TenantSqlOwnerExemptions::class, TenantSqlWriteOwnerRegistry::class] as $abstract) {
            self::assertSame($app->make($abstract), $app->make($abstract), $abstract);
        }
        self::assertInstanceOf(TenantContextResolver::class, $app->make(TenantContext::class));
        self::assertFalse(class_exists('App\\Runtime\\RuntimeApplication', false));
        Container::setInstance(null);
    }

    public function test_allows_class_is_autoloader_based(): void
    {
        $allows = KernelServiceProvider::allowsClass();
        self::assertTrue($allows(TenantContext::class));
        self::assertTrue($allows(self::class));
        self::assertFalse($allows('Foreign\\Missing\\Thing'));
        self::assertFalse($allows(''));
    }

    public function test_settings_registry_accepts_unique_scopes_only(): void
    {
        $registry = new LocalSettingsScopeRegistry;
        $registry->registerScope('school', fn (): bool => true);
        self::assertNotNull($registry->checkFor('school'));
        $this->expectException(LogicException::class);
        $registry->registerScope('school', fn (): bool => true);
    }

    public function test_tenant_context_requires_explicit_scope_and_restores_it(): void
    {
        $tenant = new TenantContextResolver;
        $school = '0190a9a0-0000-7000-8000-000000000001';
        self::assertSame($school, $tenant->runFor(new TenantKey('school', $school), fn (): ?string => $tenant->key()->storedId()));
        self::assertTrue($tenant->runFor(TenantKey::platform(), fn (): bool => $tenant->isPlatform() && $tenant->key()->storedId() === null));
        self::assertFalse($tenant->isPlatform());
        $this->expectException(LogicException::class);
        $tenant->key()->storedId();
    }

    public function test_tenant_context_rejects_non_uuid_school(): void
    {
        $this->expectException(LogicException::class);
        (new TenantContextResolver)->runFor(new TenantKey('school', 'not-a-uuid'), fn (): null => null);
    }

    public function test_null_id_is_not_platform_and_wrong_scope_is_denied(): void
    {
        $this->expectException(LogicException::class);
        new TenantKey('school', null);
    }

    public function test_person_key_may_store_only_a_null_school_column(): void
    {
        $tenant = new TenantContextResolver;
        $person = '0190a9a0-0000-7000-8000-000000000002';
        $school = '0190a9a0-0000-7000-8000-000000000001';
        $tenant->runFor(new TenantKey('person', $person), function () use ($tenant, $school): void {
            TenantKey::assertColumn($tenant, null);
            $this->expectException(LogicException::class);
            TenantKey::assertColumn($tenant, $school);
        });
    }

    public function test_explicit_platform_key_rejects_a_school_assertion(): void
    {
        $tenant = new TenantContextResolver;
        $school = '0190a9a0-0000-7000-8000-000000000001';
        $tenant->runFor(TenantKey::platform(), function () use ($tenant, $school): void {
            $this->expectException(LogicException::class);
            $tenant->assertKey(new TenantKey('school', $school));
        });
    }

    public function test_erasure_report_validates_action_and_retention_basis(): void
    {
        self::assertSame(['action' => 'retain', 'counts' => [], 'retention_basis' => 'law'], (new ErasureReport('retain', [], 'law'))->toArray());
        $this->expectException(InvalidArgumentException::class);
        new ErasureReport('retain');
    }

    public function test_state_carrier_rejects_invalid_fields(): void
    {
        self::assertSame(['status', 'phase'], (new NamedStateCarrier(['status', 'phase'], fn (): array => []))->fields);
        $this->expectException(InvalidArgumentException::class);
        new NamedStateCarrier(['Bad-Field'], fn (): array => []);
    }

    public function test_sql_guard_ignores_unregistered_tables(): void
    {
        $guard = new StateMachineSqlGuard(new StateMachineRegistry(KernelServiceProvider::allowsClass()));
        $guard->check('update "orders" set "status" = ? where id = ?');
        self::assertSame([], (new StateMachineRegistry)->tables());
    }

    public function test_write_owner_registry_rejects_foreign_classes(): void
    {
        $registry = new TenantSqlWriteOwnerRegistry(KernelServiceProvider::allowsClass());
        $registry->register(self::class, 'write');
        self::assertTrue($registry->allowsFrame(self::class, 'write'));
        self::assertFalse($registry->allowsFrame(self::class, 'other'));
        $this->expectException(LogicException::class);
        $registry->register('Foreign\\Missing\\Owner', 'write');
    }
}
