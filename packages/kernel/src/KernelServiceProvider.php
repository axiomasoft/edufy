<?php

declare(strict_types=1);

namespace Edufy\Kernel;

use App\Runtime\CompositionManifest;
use App\Runtime\RegistrationScope;
use App\Runtime\RuntimeSelection;
use Edufy\Kernel\Attachments\AttachmentRegistrar;
use Edufy\Kernel\Attachments\LocalAttachmentRegistry;
use Edufy\Kernel\Lifecycle\LifecycleRegistrar;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\LocalRetentionReaderRegistry;
use Edufy\Kernel\Lifecycle\RetentionReaderRegistrar;
use Edufy\Kernel\Settings\LocalSettingsScopeRegistry;
use Edufy\Kernel\StateMachine\StateMachineRegistrar;
use Illuminate\Support\ServiceProvider;
use LogicException;
use Platform\Contracts\PersonalDataSubjectResolvers;
use Platform\Contracts\SettingsScopeRegistrar;
use Platform\Contracts\TenantContext;
use Platform\Contracts\TenantSqlOwnerExemptions;
use Platform\Infrastructure\Lifecycle\PersonalDataSubjectResolverRegistry;
use Platform\Infrastructure\StateMachine\StateMachineRegistry;
use Platform\Infrastructure\Tenancy\TenantContextResolver;
use Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry;
use Platform\Infrastructure\Tenancy\TenantSqlWriteOwnerRegistry;
use ReflectionClass;
use ReflectionFunction;

final class KernelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $allowsClass = function (string $class): bool {
            $selection = $this->app->make(RuntimeSelection::class);
            $namespace = strtok($class, '\\');

            if (! $selection->ownsModule($namespace) && ! ($namespace === 'Chatom' && $selection->runtime() === 'community')) {
                return false;
            }
            if (! class_exists($class)) {
                return false;
            }
            $file = (new ReflectionClass($class))->getFileName();
            $base = $selection->receipt['base_path'].'/';
            if (! is_string($file) || ! str_starts_with($file, $base)) {
                return false;
            }
            $relative = substr($file, strlen($base));

            return isset($selection->receipt['artifact']['files'][$relative]);
        };
        $admitRegistration = function (string $kind, string $target, array $callbacks): void {
            $manifest = $this->app->make(CompositionManifest::class);
            $provider = $this->app->make(RegistrationScope::class)->current();
            if ($provider === null) {
                throw new LogicException('Local registration must occur under an explicit owner provider.');
            }
            $record = $manifest->recordFor($kind, $target, $provider);
            if ($record === null || ! $manifest->enabled($record) || ! isset($record['callbacks'])
                || count($record['callbacks']) !== count($callbacks) || array_diff_key($record['callbacks'], $callbacks) !== []) {
                throw new LogicException('Unknown local registration or callback set: '.$kind.' '.$target);
            }
            $base = $manifest->selection->receipt['base_path'].'/';
            foreach ($callbacks as $name => $callback) {
                $expected = $record['callbacks'][$name];
                if ($callback === null && $expected === null) {
                    continue;
                }
                if (! $callback instanceof \Closure || ! is_array($expected)) {
                    throw new LogicException('Local callback declaration differs from composition.');
                }
                $reflection = new ReflectionFunction($callback);
                $file = $reflection->getFileName();
                if (! is_string($file) || ! str_starts_with($file, $base)
                    || substr($file, strlen($base)) !== $expected['path'] || $reflection->getStartLine() !== $expected['line']
                    || hash_file('sha256', $file) !== $expected['sha256']) {
                    throw new LogicException('Foreign or changed local registration callback.');
                }
            }
        };
        $this->app->singleton(StateMachineRegistry::class, fn (): StateMachineRegistry => new StateMachineRegistry($allowsClass));
        $this->app->alias(StateMachineRegistry::class, StateMachineRegistrar::class);
        $this->app->singleton(LocalLifecycleRegistry::class, fn (): LocalLifecycleRegistry => new LocalLifecycleRegistry($allowsClass));
        $this->app->alias(LocalLifecycleRegistry::class, LifecycleRegistrar::class);
        $this->app->singleton(LocalSettingsScopeRegistry::class, fn (): LocalSettingsScopeRegistry => new LocalSettingsScopeRegistry($admitRegistration));
        $this->app->alias(LocalSettingsScopeRegistry::class, SettingsScopeRegistrar::class);
        $this->app->singleton(LocalAttachmentRegistry::class, fn (): LocalAttachmentRegistry => new LocalAttachmentRegistry($admitRegistration));
        $this->app->alias(LocalAttachmentRegistry::class, AttachmentRegistrar::class);
        $this->app->singleton(LocalRetentionReaderRegistry::class, fn (): LocalRetentionReaderRegistry => new LocalRetentionReaderRegistry($allowsClass));
        $this->app->alias(LocalRetentionReaderRegistry::class, RetentionReaderRegistrar::class);
        $this->app->scoped(TenantContext::class, TenantContextResolver::class);
        $this->app->singleton(PersonalDataSubjectResolverRegistry::class, fn (): PersonalDataSubjectResolverRegistry => new PersonalDataSubjectResolverRegistry($allowsClass));
        $this->app->alias(PersonalDataSubjectResolverRegistry::class, PersonalDataSubjectResolvers::class);
        $this->app->singleton(TenantSqlOwnerExemptionRegistry::class, fn (): TenantSqlOwnerExemptionRegistry => new TenantSqlOwnerExemptionRegistry($allowsClass));
        $this->app->alias(TenantSqlOwnerExemptionRegistry::class, TenantSqlOwnerExemptions::class);
        $this->app->singleton(TenantSqlWriteOwnerRegistry::class, fn (): TenantSqlWriteOwnerRegistry => new TenantSqlWriteOwnerRegistry($allowsClass));
    }
}
