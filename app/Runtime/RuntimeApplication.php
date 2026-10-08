<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Support\ServiceProvider;

final class RuntimeApplication extends \Illuminate\Foundation\Application
{
    public readonly CompositionManifest $composition;
    public readonly CacheIdentity $cacheIdentity;
    public readonly RegistrationScope $registrationScope;
    public readonly CompositionTrace $compositionTrace;

    public function __construct(string $basePath, public readonly RuntimeSelection $selection)
    {
        $this->composition = new CompositionManifest($selection);
        $this->cacheIdentity = new CacheIdentity($selection->receipt);
        $this->registrationScope = new RegistrationScope;
        $this->compositionTrace = new CompositionTrace;
        parent::__construct($basePath);
        $this->useStoragePath($selection->receipt['storage_root']);
        foreach ([RuntimeSelection::class => $selection, CompositionManifest::class => $this->composition,
            CacheIdentity::class => $this->cacheIdentity, RegistrationScope::class => $this->registrationScope,
            CompositionTrace::class => $this->compositionTrace] as $abstract => $instance) {
            $this->instance($abstract, $instance);
        }
        $this->singleton(PackageManifest::class, fn () => new ClosedPackageManifest($this->composition, $this->cacheIdentity));
        $this->singleton('router', fn ($app) => new RuntimeRouter($app['events'], $app));
        $this->bind(LoadConfiguration::class, LoadRuntimeConfiguration::class);
        $this->singleton(Auth\PrincipalResolver::class, Auth\UnavailablePrincipalResolver::class);
        $this->afterResolving('auth', function ($auth): void {
            $auth->extend('principal', fn () => new Auth\PrincipalGuard($this->make(Auth\PrincipalResolver::class)));
        });
        foreach (['queue', 'queue.worker', 'queue.listener', 'queue.connection',
            \Illuminate\Queue\QueueManager::class, \Illuminate\Queue\Worker::class,
            \Illuminate\Queue\Listener::class, \Illuminate\Queue\SyncQueue::class] as $abstract) {
            $this->beforeResolving($abstract, function (): never {
                // Admission precedes payload construction and framework failure callbacks.
                // B1 replaces this explicit unavailable surface with versioned JSON delivery.
                throw new CapabilityUnavailable($this->selection->runtime().'.queue.delivery', $this->selection->runtime(), 'B1_JSON_dispatcher_pending');
            });
        }
        $this->afterResolving('view.engine.resolver', function ($resolver): void {
            foreach (['blade', 'php'] as $engine) {
                $resolver->register($engine, fn () => UnavailableViewEngine::reject($this->selection));
            }
        });
    }

    public function register($provider, $force = false)
    {
        $class = is_string($provider) ? $provider : $provider::class;
        $this->composition->requireProvider($class);

        return $this->registrationScope->run($class, function () use ($provider, $class, $force) {
            $registered = parent::register($provider, $force);
            $this->compositionTrace->record('providers', ['class' => $class, 'phase' => 'register']);

            return $registered;
        });
    }

    protected function bootProvider(ServiceProvider $provider)
    {
        $this->registrationScope->run($provider::class, function () use ($provider): void {
            parent::bootProvider($provider);
            $this->compositionTrace->record('providers', ['class' => $provider::class, 'phase' => 'boot']);
        });
    }

    public function booting($callback)
    {
        parent::booting($this->scopedCallback($callback));
    }

    public function booted($callback)
    {
        parent::booted($this->scopedCallback($callback));
    }

    public function afterResolving($abstract, $callback = null)
    {
        if ($abstract instanceof \Closure && $callback === null) {
            parent::afterResolving($this->scopedCallback($abstract));
        } else {
            parent::afterResolving($abstract, $this->scopedCallback($callback));
        }
    }

    private function scopedCallback(callable $callback): \Closure
    {
        $provider = $this->registrationScope->current();

        return $provider === null ? \Closure::fromCallable($callback)
            : fn (...$arguments) => $this->registrationScope->run($provider, fn () => $callback(...$arguments));
    }

    public function registerConfiguredProviders()
    {
        $providers = $this->composition->configuredProviders();
        if ($this['config']->get('app.providers') !== $providers) {
            throw new \RuntimeException('Configured provider list changed outside the composition.');
        }
        $this->make(PackageManifest::class)->providers();
        (new SealedProviderRepository($this, $this->cacheIdentity))->load($providers);
        $this->fireAppCallbacks($this->registeredCallbacks);
    }

    protected function registerLaravelCloudServices()
    {
        // This deployment surface is not in the closed application composition.
        if (laravel_cloud()) {
            throw new \RuntimeException('Laravel Cloud requires an explicit runtime composition.');
        }
    }

    public function getCachedConfigPath() { return $this->cacheIdentity->path('config'); }
    public function getCachedRoutesPath() { return $this->cacheIdentity->path('routes'); }
    public function getCachedEventsPath() { return $this->cacheIdentity->path('events'); }
    public function getCachedServicesPath() { return $this->cacheIdentity->path('services'); }
    public function getCachedPackagesPath() { return $this->cacheIdentity->path('packages'); }

    public function handleCommand($input)
    {
        $command = $input->getFirstArgument() ?? 'list';
        if (preg_match('/^(config|route|event|view|cache):(?:cache|clear)$|^optimize(?::clear)?$|^package:discover$/D', $command)) {
            throw new \RuntimeException('Native cache mutation is disabled; use the closed build runner.');
        }
        $record = $this->composition->recordFor('command', $command);
        if ($record === null || ! $this->composition->enabled($record)) {
            throw new \RuntimeException('Command is unavailable for this process role: '.$command);
        }
        $this->composition->requireOperation($record);

        return parent::handleCommand($input);
    }
}
