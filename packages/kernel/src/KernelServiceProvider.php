<?php

declare(strict_types=1);

namespace Edufy\Kernel;

use Closure;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Attachments\LocalAttachmentRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolverRegistry;
use Edufy\Kernel\Lifecycle\PersonalDataSubjectResolvers;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Edufy\Kernel\Settings\ScopeAncestryLeases;
use Edufy\Kernel\Settings\SettingsScopeRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Edufy\Kernel\StateMachine\StateMachineRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantContextResolver;
use Edufy\Kernel\Tenancy\TenantSqlCarrierPolicies;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptionRegistry;
use Edufy\Kernel\Tenancy\TenantSqlOwnerExemptions;
use Edufy\Kernel\Tenancy\TenantSqlWriteOwnerRegistry;
use Illuminate\Support\ServiceProvider;

/**
 * Plain chassis provider: in-process registries of one service.
 *
 * Each service is its own Laravel application (ADR-006), so a class is
 * "local" exactly when its service autoloader can load it. The legacy
 * single-root composition witness/admission (legacy app/Runtime) is retired.
 */
final class KernelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $allowsClass = self::allowsClass();

        $this->app->singleton(StateMachineRegistry::class, fn (): StateMachineRegistry => new StateMachineRegistry($allowsClass));
        $this->app->alias(StateMachineRegistry::class, StateMachineRegistrar::class);
        $this->app->singleton(LocalLifecycleRegistry::class, fn (): LocalLifecycleRegistry => new LocalLifecycleRegistry($allowsClass));
        $this->app->alias(LocalLifecycleRegistry::class, LifecycleRegistrar::class);
        $this->app->singleton(LocalSettingsScopeRegistry::class, fn (): LocalSettingsScopeRegistry => new LocalSettingsScopeRegistry);
        $this->app->alias(LocalSettingsScopeRegistry::class, SettingsScopeRegistrar::class);
        $this->app->singleton(LocalAttachmentRegistry::class, fn (): LocalAttachmentRegistry => new LocalAttachmentRegistry);
        $this->app->alias(LocalAttachmentRegistry::class, AttachmentRegistrar::class);
        $this->app->singleton(LocalRetentionReaderRegistry::class, fn (): LocalRetentionReaderRegistry => new LocalRetentionReaderRegistry($allowsClass));
        $this->app->alias(LocalRetentionReaderRegistry::class, RetentionReaderRegistrar::class);
        $this->app->scoped(TenantContext::class, TenantContextResolver::class);
        $this->app->singleton(PersonalDataSubjectResolverRegistry::class, fn (): PersonalDataSubjectResolverRegistry => new PersonalDataSubjectResolverRegistry($allowsClass));
        $this->app->alias(PersonalDataSubjectResolverRegistry::class, PersonalDataSubjectResolvers::class);
        $this->app->singleton(TenantSqlOwnerExemptionRegistry::class, fn (): TenantSqlOwnerExemptionRegistry => new TenantSqlOwnerExemptionRegistry($allowsClass));
        $this->app->alias(TenantSqlOwnerExemptionRegistry::class, TenantSqlOwnerExemptions::class);
        $this->app->singleton(TenantSqlWriteOwnerRegistry::class, fn (): TenantSqlWriteOwnerRegistry => new TenantSqlWriteOwnerRegistry($allowsClass));
        $this->app->singleton(TenantSqlCarrierPolicies::class, fn (): TenantSqlCarrierPolicies => new TenantSqlCarrierPolicies($allowsClass));
        $this->app->singleton(ScopeAncestryLeases::class, fn (): ScopeAncestryLeases => new ScopeAncestryLeases($allowsClass));
    }

    /** @return Closure(string): bool */
    public static function allowsClass(): Closure
    {
        return static fn (string $class): bool => $class !== '' && (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class));
    }
}
