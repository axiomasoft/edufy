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

    private readonly object $writerKey;
    private readonly SourceDIAdmission $sourceDI;
    private readonly BindingAdmission $bindingAdmission;
    private readonly ContextualAdmission $contextualAdmission;
    private ?object $bindingTicket = null;
    private array $extenderLedger = [];

    public function __construct(string $basePath, public readonly RuntimeSelection $selection)
    {
        $this->composition = new CompositionManifest($selection);
        $this->cacheIdentity = new CacheIdentity($selection->receipt);
        $this->writerKey = new \stdClass;
        $this->registrationScope = new RegistrationScope($this->writerKey);
        $this->compositionTrace = new CompositionTrace;
        $this->sourceDI = new SourceDIAdmission($selection, $this->registrationScope, $this->compositionTrace);
        $this->bindingAdmission = new BindingAdmission($this->writerKey, $this, $this->sourceDI);
        $this->contextualAdmission = new ContextualAdmission($this->writerKey, $this, $this->sourceDI);
        parent::__construct($basePath);
        $this->useStoragePath($selection->receipt['storage_root']);
        foreach ([RuntimeSelection::class => $selection, CompositionManifest::class => $this->composition,
            CacheIdentity::class => $this->cacheIdentity, RegistrationScope::class => $this->registrationScope,
            CompositionTrace::class => $this->compositionTrace] as $abstract => $instance) {
            $this->instance($abstract, $instance);
        }
        $this->registrationScope->run($this->writerKey, self::class, 'runtime_init', function (): void {
        $this->singleton(PackageManifest::class, fn () => new ClosedPackageManifest($this->composition, $this->cacheIdentity));
        $this->singleton('router', fn ($app) => new RuntimeRouter($app['events'], $app));
        $this->bind(LoadConfiguration::class, LoadRuntimeConfiguration::class);
        $this->singleton(Auth\PrincipalResolver::class, Auth\UnavailablePrincipalResolver::class);
        });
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

    protected function registerBaseBindings()
    {
        $this->registrationScope->run($this->writerKey, \Illuminate\Foundation\Application::class, 'base_bindings', fn () => parent::registerBaseBindings());
    }

    public function assertDIIntegrity(): void
    {
        $this->bindingAdmission->checkState($this->instances, $this->aliases);
        $this->contextualAdmission->check();
        $this->bindingAdmission->checkTables($this->bindings);
        if ($this->extenders !== $this->extenderLedger) { $this->sourceDI->deny('extender_table_identity_mismatch'); }
        if ($this->afterResolvingAttributeCallbacks !== []) {
            $this->sourceDI->deny('attribute_callback_table_mutated');
        }
    }

    public function registerContextual(string $id): void
    {
        [$target, $selector, $wrapper] = $this->contextualAdmission->register($this->writerKey, $id, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        parent::addContextualBinding($target, $selector, $wrapper);
    }

    public function when($concrete) { $this->sourceDI->deny(); }
    public function addContextualBinding($concrete, $abstract, $implementation) { $this->sourceDI->deny(); }
    public function whenHasAttribute(string $attribute, \Closure $handler) { $this->sourceDI->deny(); }
    public function afterResolvingAttribute(string $attribute, \Closure $callback) { $this->sourceDI->deny(); }
    public function resolveFromAttribute(\ReflectionAttribute $attribute, \ReflectionParameter $parameter) { $this->sourceDI->deny(); }

    public function fireAfterResolvingAttributeCallbacks(array $attributes, $object)
    {
        $this->assertDIIntegrity();
        $this->sourceDI->reflectionAttributes($attributes);
        // Proven inert metadata has no DI constructor, handler or after callback.
    }

    protected function resolveConcreteFromAttributes(\ReflectionClass $reflected)
    {
        $this->sourceDI->reflectionAttributes($reflected->getAttributes());
        return null;
    }

    protected function resolveDependencies(array $dependencies)
    {
        $this->assertDIIntegrity();
        if ($dependencies !== []) {
            $this->sourceDI->parameters($dependencies[0]->getDeclaringFunction());
        }
        return parent::resolveDependencies($dependencies);
    }

    protected function getContextualConcrete($abstract)
    {
        $this->assertDIIntegrity();
        return parent::getContextualConcrete($abstract);
    }

    protected function findInContextualBindings($abstract)
    {
        $this->assertDIIntegrity();
        return parent::findInContextualBindings($abstract);
    }

    protected function resolve($abstract, $parameters = [], $raiseEvents = true)
    {
        $this->assertDIIntegrity();
        $canonical = $this->getAlias($abstract);
        $this->loadDeferredProviderIfNeeded($canonical);
        if (! isset($this->bindings[$canonical]) && ! isset($this->instances[$canonical])) {
            $this->sourceDI->beforeClass($canonical);
        }
        $frame = $this->bindingAdmission->enterResolution($this->writerKey, $canonical, $parameters);
        $with = $this->with;
        $stack = $this->buildStack;
        try {
            $value = parent::resolve($abstract, $parameters, $raiseEvents);
            $this->bindingAdmission->captureParentCache($this->writerKey, $frame, $value, $this->instances);
            $this->assertDIIntegrity();
            return $value;
        } finally {
            $this->with = $with;
            $this->buildStack = $stack;
            $this->bindingAdmission->leaveResolution($this->writerKey, $frame);
        }
    }

    public function build($concrete)
    {
        $this->assertDIIntegrity();
        $stack = $this->buildStack;
        if ($concrete instanceof \Closure) {
            $claim = $this->bindingAdmission->claimBuild($this->writerKey, $this->bindingAdmission->currentFrame(), $concrete,
                debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
            try {
                $value = parent::build($concrete);
                $this->assertDIIntegrity();
                if (($frame = $this->bindingAdmission->currentFrame()) !== null) {
                    $this->bindingAdmission->producedValue($this->writerKey, $frame, $value);
                }
                return $value;
            } finally {
                $this->buildStack = $stack;
                $this->bindingAdmission->finishBuild($this->writerKey, $claim);
            }
        }
        if (! is_string($concrete)) { $this->sourceDI->deny('unsupported_build_target'); }
        $this->sourceDI->beforeClass($concrete);
        try {
            $value = parent::build($concrete);
            $this->assertDIIntegrity();
            if (($frame = $this->bindingAdmission->currentFrame()) !== null) {
                $this->bindingAdmission->producedValue($this->writerKey, $frame, $value);
            }
            return $value;
        } finally {
            $this->buildStack = $stack;
        }
    }

    protected function getExtenders($abstract)
    {
        $this->assertDIIntegrity();
        $frame = $this->bindingAdmission->currentFrame();
        return array_map(fn (\Closure $extender): \Closure => function ($value, $app) use ($extender, $frame) {
            $this->assertDIIntegrity();
            $result = $extender($value, $app);
            $this->assertDIIntegrity();
            if ($frame !== null) { $this->bindingAdmission->producedValue($this->writerKey, $frame, $result); }
            return $result;
        }, parent::getExtenders($abstract));
    }

    protected function fireResolvingCallbacks($abstract, $object)
    {
        if (($frame = $this->bindingAdmission->currentFrame()) === null || $frame->abstract !== $abstract) {
            $this->sourceDI->deny('parent_cache_resolution_frame_missing');
        }
        // Parent resolve caches the value before callbacks. Authenticate that exact
        // produced value before a callback may perform a nested resolution.
        $this->bindingAdmission->captureParentCache($this->writerKey, $frame, $object, $this->instances);
        $this->assertDIIntegrity();
        parent::fireResolvingCallbacks($abstract, $object);
        $this->assertDIIntegrity();
    }

    public function call($callback, array $parameters = [], $defaultMethod = null)
    {
        $this->assertDIIntegrity();
        $this->sourceDI->beforeCallable($callback, $defaultMethod);
        return parent::call($callback, $parameters, $defaultMethod);
    }

    public function bind($abstract, $concrete = null, $shared = false)
    {
        if ($this->bindingTicket !== null) {
            $this->bindingAdmission->relay($this->writerKey, $this->bindingTicket, $abstract, $concrete,
                'Illuminate\\Container\\Container::singleton', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
            return parent::bind($abstract, $concrete, $shared);
        }
        $this->installBinding('bind', $abstract, $concrete, $shared ? 'shared' : 'transient', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function singleton($abstract, $concrete = null)
    {
        if ($this->bindingTicket !== null) {
            $this->bindingAdmission->relay($this->writerKey, $this->bindingTicket, $abstract, $concrete,
                'Illuminate\\Container\\Container::scoped', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
            return parent::singleton($abstract, $concrete);
        }
        $this->installBinding('singleton', $abstract, $concrete, 'shared', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function scoped($abstract, $concrete = null)
    {
        $this->installBinding('scoped', $abstract, $concrete, 'scoped', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    private function installBinding(string $api, mixed $abstract, mixed $concrete, string $lifetime, array $caller): void
    {
        $caller['api'] = $api;
        $ticket = $this->bindingAdmission->prepareRegistration($this->writerKey, $this->registrationScope, $abstract, $concrete, $lifetime, $caller);
        $bindings = $this->bindings; $scoped = $this->scopedInstances; $instances = $this->instances; $aliases = $this->aliases;
        $this->bindingTicket = $ticket;
        try {
            // The ticket is prepared before scoped mutates its list. Every inherited
            // singleton/scoped relay re-enters only through the exact indexed call site.
            match ($api) {
                'singleton' => parent::singleton($abstract, $concrete),
                'scoped' => parent::scoped($abstract, $concrete),
                'bind' => parent::bind($abstract, $concrete, $lifetime !== 'transient'),
            };
            $this->bindingAdmission->commitRegistration($this->writerKey, $ticket, $this->bindings[$abstract]['concrete']);
        } catch (\Throwable $error) {
            $this->bindings = $bindings; $this->scopedInstances = $scoped; $this->instances = $instances; $this->aliases = $aliases;
            $this->bindingAdmission->abortRegistration($this->writerKey, $ticket);
            throw $error;
        } finally {
            $this->bindingTicket = null;
        }
    }

    protected function getClosure($abstract, $concrete)
    {
        if ($this->bindingTicket === null) { $this->sourceDI->deny('class_wrapper_without_registration_ticket'); }
        return parent::getClosure($abstract, $concrete);
    }

    public function bindIf($abstract, $concrete = null, $shared = false) { $this->sourceDI->deny(); }
    public function singletonIf($abstract, $concrete = null) { $this->sourceDI->deny(); }
    public function scopedIf($abstract, $concrete = null) { $this->sourceDI->deny(); }
    public function extend($abstract, \Closure $closure)
    {
        $this->assertDIIntegrity();
        if ($abstract !== 'url' || isset($this->extenderLedger[$abstract]) || $this->resolved($abstract)) { $this->sourceDI->deny('extender_replacement_not_admitted'); }
        $this->sourceDI->callback('extend', $abstract, $closure, $this->registrationScope, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        parent::extend($abstract, $closure);
        $this->extenderLedger[$abstract] = [$closure];
    }

    public function instance($abstract, $instance)
    {
        $this->assertDIIntegrity();
        if (! is_string($abstract)) { $this->sourceDI->deny('supplied_instance_key_not_admitted'); }
        $canonical = $this->getAlias($abstract);
        if ($this->bindingAdmission->has($canonical) || $this->contextualAdmission->protects($canonical)
            || $this->contextualAdmission->protects($abstract)) {
            $this->sourceDI->deny('recorded_binding_instance_requires_source_provenance');
        }
        $this->sourceDI->suppliedInstance($abstract, $instance, $this, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2), $this->bindingAdmission->activeFactoryRecipe());
        // Commit only the proven explicit value before parent rebound callbacks.
        $this->bindingAdmission->suppliedInstance($this->writerKey, $abstract, $instance);
        $result = parent::instance($abstract, $instance);
        $this->assertDIIntegrity();
        return $result;
    }

    public function alias($abstract, $alias)
    {
        $this->assertDIIntegrity();
        if (! is_string($abstract) || ! is_string($alias)) { $this->sourceDI->deny('alias_key_not_admitted'); }
        if ($this->contextualAdmission->protects($abstract) || $this->contextualAdmission->protects($alias)
            || $this->contextualAdmission->protects($this->getAlias($abstract))) {
            $this->sourceDI->deny('contextual_alias_not_admitted');
        }
        if ($this->bindingAdmission->has($alias)) { $this->sourceDI->deny('binding_alias_replacement_not_admitted'); }
        $this->bindingAdmission->prepareAlias($abstract, $alias);
        parent::alias($abstract, $alias);
        $this->bindingAdmission->commitAlias($this->writerKey, $abstract, $alias);
        $this->assertDIIntegrity();
    }

    public function offsetSet($offset, $value): void { $this->sourceDI->deny(); }
    public function offsetUnset($offset): void { $this->sourceDI->deny(); }
    public function flush() { $this->sourceDI->deny(); }
    public function forgetExtenders($abstract) { $this->sourceDI->deny(); }
    public function forgetInstance($abstract)
    {
        $this->assertDIIntegrity();
        if ($this->contextualAdmission->protects($this->getAlias($abstract))) { $this->sourceDI->deny(); }
        parent::forgetInstance($abstract);
        $this->bindingAdmission->forgetInstances($this->writerKey, [$abstract]);
        $this->assertDIIntegrity();
    }

    public function forgetInstances()
    {
        $this->assertDIIntegrity();
        $abstracts = array_keys($this->instances);
        parent::forgetInstances();
        $this->bindingAdmission->forgetInstances($this->writerKey, $abstracts);
        $this->assertDIIntegrity();
    }

    public function forgetScopedInstances()
    {
        $this->assertDIIntegrity();
        $abstracts = array_keys($this->instances);
        parent::forgetScopedInstances();
        $this->bindingAdmission->forgetInstances($this->writerKey, array_diff($abstracts, array_keys($this->instances)));
        $this->assertDIIntegrity();
    }


    public function register($provider, $force = false)
    {
        if ($force) { $this->sourceDI->deny('forced_provider_registration_not_admitted'); }
        $class = is_string($provider) ? $provider : $provider::class;
        $this->composition->requireProvider($class);

        return $this->registrationScope->run($this->writerKey, $class, 'register', function () use ($provider, $class, $force) {
            $registered = parent::register($provider, $force);
            $this->assertDIIntegrity();
            $this->compositionTrace->record('providers', ['class' => $class, 'phase' => 'register']);

            return $registered;
        });
    }

    protected function bootProvider(ServiceProvider $provider)
    {
        $this->registrationScope->run($this->writerKey, $provider::class, 'boot', function () use ($provider): void {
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
            : fn (...$arguments) => $this->registrationScope->run($this->writerKey, $provider, 'callback', fn () => $callback(...$arguments));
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
