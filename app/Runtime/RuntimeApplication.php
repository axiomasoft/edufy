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
    private readonly CallbackAdmission $callbackAdmission;
    private readonly RecordBindingAdmission $recordBindings;
    private ?\Illuminate\Foundation\Configuration\ApplicationBuilder $runtimeBuilder = null;
    private bool $builderActive = false;
    private ?\WeakMap $providerCallbacks = null;
    private ?object $activeCallbackFrame = null;
    private ?object $bindingTicket = null;
    private array $extenderLedger = [];
    private ?object $constructorToken = null;
    private ?object $instanceSeal = null;
    private bool $constructorActive = false;
    private bool $globalAssigned = false;
    private ?\Closure $committedEnvironmentResolver = null;
    private ?object $environmentFrame = null;
    private ?object $environmentSetup = null;
    private ?object $intrinsicTicket = null;
    private ?\Closure $activeExtender = null;
    private ?ServiceProvider $deferredProvider = null;
    private ?string $deferredClass = null;
    private ?ServiceProvider $activeProvider = null;
    private array $providerLedger = [];

    public function __construct(string $basePath, public readonly RuntimeSelection $selection)
    {
        if ($basePath !== $selection->receipt['base_path']) {
            throw new CapabilityUnavailable('runtime.di.contextual.registration', $selection->runtime(), 'application_selection_base_path_mismatch');
        }
        $this->composition = new CompositionManifest($selection);
        $this->cacheIdentity = new CacheIdentity($selection->receipt);
        $this->writerKey = new \stdClass;
        $this->registrationScope = new RegistrationScope($this->writerKey);
        $this->compositionTrace = new CompositionTrace;
        $this->sourceDI = new SourceDIAdmission($selection, $this->registrationScope, $this->compositionTrace);
        $this->recordBindings = new RecordBindingAdmission($this, $this->sourceDI);
        $this->bindingAdmission = new BindingAdmission($this->writerKey, $this, $this->sourceDI, $this->recordBindings);
        $this->contextualAdmission = new ContextualAdmission($this->writerKey, $this, $this->sourceDI);
        $this->callbackAdmission = new CallbackAdmission($this->writerKey, $this->sourceDI);
        $this->constructorToken = new \stdClass;
        $this->constructorActive = true;
        try {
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
            $this->assertDIIntegrity();
            $this->instanceSeal = static fn (): null => null;
        } finally {
            $this->constructorToken = null;
            $this->constructorActive = false;
        }
    }

    public function initializeBuilder(\Illuminate\Foundation\Configuration\ApplicationBuilder $builder, \Closure $configure): void
    {
        $this->assertHelperReady();
        if ($this->runtimeBuilder !== null || $this->builderActive || $this->instanceSeal === null) { $this->sourceDI->deny('builder_entry_already_consumed'); }
        $this->sourceDI->classEntry($builder::class);
        if ($builder::class !== \Illuminate\Foundation\Configuration\ApplicationBuilder::class
            || (new \ReflectionProperty($builder, 'app'))->getValue($builder) !== $this
            || (new \ReflectionFunction($configure))->getClosureThis() !== null
            || (new \ReflectionFunction($configure))->getStaticVariables() !== ['app' => $this]) {
            $this->sourceDI->deny('builder_selected_entry_identity_mismatch');
        }
        $this->sourceDI->origin('initializeBuilder', null, 'builder_init', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0], $configure, '<file>');
        $this->runtimeBuilder = $builder; $this->builderActive = true;
        try { $configure($builder); $this->assertDIIntegrity(); }
        finally { $this->builderActive = false; }
    }

    public static function configure(?string $basePath = null)
    {
        throw new CapabilityUnavailable('runtime.di.contextual.registration', 'unselected', 'configure_not_admitted');
    }

    public static function setInstance(?\Illuminate\Contracts\Container\Container $container = null)
    {
        if (! $container instanceof self || $container->constructorToken === null || ! $container->constructorActive
            || $container->globalAssigned || $container->registrationScope->phase() !== 'base_bindings') {
            throw new CapabilityUnavailable('runtime.di.contextual.registration', 'unselected', 'global_setter_origin_not_admitted');
        }
        $container->sourceDI->sourceCall('Illuminate\\Foundation\\Application::registerBaseBindings',
            'static::setInstance($this)', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        $container->constructorToken = null;
        $result = parent::setInstance($container);
        $container->globalAssigned = true;
        return $result;
    }

    public static function getInstance()
    {
        $instance = static::$instance;
        if (! $instance instanceof self || $instance->instanceSeal === null) {
            throw new CapabilityUnavailable('runtime.di.contextual.registration', 'unselected', 'cold_global_getter_not_admitted');
        }
        $instance->sourceDI->classEntry(self::class);
        $instance->sourceDI->classEntry(\Illuminate\Foundation\Application::class);
        $instance->sourceDI->classEntry(\Illuminate\Container\Container::class);
        $instance->assertDIIntegrity();
        return $instance;
    }

    protected function registerBaseBindings()
    {
        $this->registrationScope->run($this->writerKey, \Illuminate\Foundation\Application::class, 'base_bindings', fn () => parent::registerBaseBindings());
    }

    public function assertDIIntegrity(): void
    {
        if ($this->globalAssigned && (static::$instance !== $this
            || (! $this->constructorActive && $this->instanceSeal === null))) {
            $this->sourceDI->deny('shared_global_instance_identity_mismatch');
        }
        if ($this->serviceProviders !== $this->providerLedger) { $this->sourceDI->deny('provider_table_identity_mismatch'); }
        foreach ($this->providerLedger as $provider) {
            if ((new \ReflectionProperty(ServiceProvider::class, 'app'))->getValue($provider) !== $this) {
                $this->sourceDI->deny('registered_provider_application_identity_mismatch');
            }
        }
        if ($this->runtimeBuilder !== null && (new \ReflectionProperty($this->runtimeBuilder, 'app'))->getValue($this->runtimeBuilder) !== $this) {
            $this->sourceDI->deny('committed_builder_application_identity_mismatch');
        }
        if ($this->methodBindings !== []) { $this->sourceDI->deny('method_binding_table_identity_mismatch'); }
        if ($this->environmentResolver !== $this->committedEnvironmentResolver) { $this->sourceDI->deny('environment_resolver_identity_mismatch'); }
        $this->callbackAdmission->check($this->callbackTables());
        $this->bindingAdmission->checkState($this->instances, $this->aliases);
        $this->contextualAdmission->check();
        $this->bindingAdmission->checkTables($this->bindings);
        if ($this->extenders !== $this->extenderLedger) { $this->sourceDI->deny('extender_table_identity_mismatch'); }
        if ($this->afterResolvingAttributeCallbacks !== []) {
            $this->sourceDI->deny('attribute_callback_table_mutated');
        }
    }

    private function callbackTables(): array
    {
        return ['reboundCallbacks' => $this->reboundCallbacks, 'beforeResolvingCallbacks' => $this->beforeResolvingCallbacks,
            'resolvingCallbacks' => $this->resolvingCallbacks, 'afterResolvingCallbacks' => $this->afterResolvingCallbacks,
            'globalBeforeResolvingCallbacks' => $this->globalBeforeResolvingCallbacks,
            'globalResolvingCallbacks' => $this->globalResolvingCallbacks,
            'globalAfterResolvingCallbacks' => $this->globalAfterResolvingCallbacks,
            'registeredCallbacks' => $this->registeredCallbacks, 'bootingCallbacks' => $this->bootingCallbacks,
            'bootedCallbacks' => $this->bootedCallbacks];
    }

    private function assertHelperReady(): void
    {
        $this->assertDIIntegrity();
        if (! $this->globalAssigned || static::$instance !== $this
            || (! $this->constructorActive && $this->instanceSeal === null)) { $this->sourceDI->deny('helper_global_origin_missing'); }
        $this->sourceDI->warmHelper();
    }

    public function bindMethod($method, $callback) { $this->sourceDI->deny('method_binding_not_admitted'); }
    public function callMethodBinding($method, $instance) { $this->sourceDI->deny('method_binding_not_admitted'); }
    public function hasMethodBinding($method)
    {
        $this->assertDIIntegrity();
        return parent::hasMethodBinding($method);
    }

    /** Read-only validation; possession of a class or this public method grants no origin. */
    public function assertConfigurationBootstrapper(LoadRuntimeConfiguration $bootstrapper): void
    {
        $this->assertHelperReady();
        if (! $this->bindingAdmission->producedBy($bootstrapper, 'di.base.recipe.17') || $this->bound('env')
            || $this->environmentFrame !== null || $this->environmentSetup !== null || $this->environmentResolver !== null) {
            $this->sourceDI->deny('configuration_bootstrapper_origin_not_admitted');
        }
    }

    private function configurationOrigin(array $trace): LoadRuntimeConfiguration
    {
        $bootstrapper = $trace[1]['object'] ?? null;
        if (! $bootstrapper instanceof LoadRuntimeConfiguration
            || ($trace[1]['class'] ?? null) !== LoadConfiguration::class
            || ($trace[1]['function'] ?? null) !== 'bootstrap'
            || ($trace[2]['object'] ?? null) !== $bootstrapper
            || ($trace[2]['class'] ?? null) !== LoadRuntimeConfiguration::class
            || ($trace[2]['function'] ?? null) !== 'bootstrap'
            || ! $this->bindingAdmission->producedBy($bootstrapper, 'di.base.recipe.17')) {
            $this->sourceDI->deny('environment_parent_bootstrap_origin_mismatch');
        }
        $this->sourceDI->sourceCall(LoadRuntimeConfiguration::class.'::bootstrap', 'parent::bootstrap($app)', $trace[1]);
        return $bootstrapper;
    }

    public function detectEnvironment(\Closure $callback)
    {
        $this->assertHelperReady();
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 3);
        $bootstrapper = $this->configurationOrigin($trace);
        if ($this->environmentFrame !== null || $this->environmentSetup !== null || $this->bound('env')) {
            $this->sourceDI->deny('environment_detection_origin_already_consumed');
        }
        $origin = $this->sourceDI->origin('detectEnvironment', null, 'configuration_bootstrap', $trace[0], $callback,
            'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap');
        $config = $this->instances['config'] ?? null;
        if (! $config instanceof \Illuminate\Config\Repository
            || (new \ReflectionFunction($callback))->getStaticVariables() !== ['config' => $config]) {
            $this->sourceDI->deny('environment_config_capture_identity_mismatch');
        }
        $this->sourceDI->classEntry(\Illuminate\Foundation\EnvironmentDetector::class);
        $frame = (object) ['assigned' => false, 'bootstrapper' => $bootstrapper, 'config' => $config, 'origin' => $origin];
        $this->environmentFrame = $frame;
        try {
            $result = parent::detectEnvironment($callback);
            if (! is_string($result) || ! $frame->assigned) { $this->sourceDI->deny('environment_result_not_admitted'); }
            $this->environmentSetup = $frame;
            return $result;
        } finally { $this->environmentFrame = null; $this->intrinsicTicket = null; }
    }

    public function resolveEnvironmentUsing(?callable $callback)
    {
        $this->assertHelperReady();
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 3);
        $bootstrapper = $this->configurationOrigin($trace);
        if (! $callback instanceof \Closure || $this->environmentSetup === null
            || $this->environmentSetup->bootstrapper !== $bootstrapper || $this->committedEnvironmentResolver !== null
            || $this->environmentSetup->config !== ($this->instances['config'] ?? null)) {
            $this->sourceDI->deny('environment_resolver_setup_not_admitted');
        }
        $this->sourceDI->origin('resolveEnvironmentUsing', null, 'configuration_bootstrap', $trace[0], null,
            'Illuminate\\Foundation\\Bootstrap\\LoadConfiguration::bootstrap');
        $reflection = new \ReflectionFunction($callback);
        $method = new \ReflectionMethod(\Illuminate\Foundation\Application::class, 'environment');
        $this->sourceDI->member('Illuminate\\Foundation\\Application::environment');
        if ($reflection->getClosureThis() !== $this || $reflection->getName() !== 'environment'
            || $reflection->getFileName() !== $method->getFileName() || $reflection->getStartLine() !== $method->getStartLine()
            || $reflection->getEndLine() !== $method->getEndLine() || ! $reflection->isVariadic()
            || count($reflection->getParameters()) !== 1 || $reflection->getStaticVariables() !== []) {
            $this->sourceDI->deny('environment_bound_method_identity_mismatch');
        }
        $this->committedEnvironmentResolver = $callback;
        try { parent::resolveEnvironmentUsing($callback); }
        finally { $this->environmentSetup = null; }
        $this->assertDIIntegrity();
    }

    public function currentEnvironmentIs($environments)
    {
        $this->assertHelperReady();
        return parent::currentEnvironmentIs($environments);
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
            // The exact constructor queue callbacks must retain their unavailable envelopes
            // before class discovery can reject a deliberately unbound queue surface.
            if ($raiseEvents && isset($this->beforeResolvingCallbacks[$canonical])) {
                parent::fireBeforeResolvingCallbacks($canonical, $parameters);
            }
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
                $this->assertHelperReady();
                $value = parent::build($concrete);
                if (($this->bindingAdmission->activeFactoryRecipe()['id'] ?? null) === 'di.base.recipe.03') {
                    if (! $value instanceof \Illuminate\Events\Dispatcher) { $this->sourceDI->deny('dispatcher_factory_result_mismatch'); }
                    $this->callbackAdmission->sealDispatcher($this->writerKey, $value, $concrete, fn () => $this->assertHelperReady());
                }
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
            $this->assertHelperReady();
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
        return array_map(fn (\Closure $extender): \Closure => function ($value, $app) use ($extender, $frame, $abstract) {
            $this->assertHelperReady();
            if ($app !== $this || $this->activeExtender !== null || ($this->extenderLedger[$abstract][0] ?? null) !== $extender) {
                $this->sourceDI->deny('extender_invocation_origin_mismatch');
            }
            $this->activeExtender = $extender;
            try { $result = $extender($value, $app); }
            finally { $this->activeExtender = null; }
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
        if ($callback instanceof \Closure && $this->providerCallbacks !== null) {
            foreach ($this->providerCallbacks as $provider => $tables) {
                foreach ($tables as $api => $callbacks) {
                    foreach ($callbacks as $original) {
                        if (! $this->sourceDI->sameClosureSite($callback, $original)) { continue; }
                        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 2);
                        if ($callback !== $original || $this->activeProvider !== $provider
                            || $this->registrationScope->phase() !== 'boot' || ($trace[1]['object'] ?? null) !== $provider) {
                            $this->sourceDI->deny('provider_local_callback_direct_call_not_admitted');
                        }
                        $symbol = 'Illuminate\\Support\\ServiceProvider::call'.($api === 'booting' ? 'Booting' : 'Booted').'Callbacks';
                        $this->sourceDI->sourceCall($symbol, '$this->app->call($this->'.$api.'Callbacks[$index])', $trace[0]);
                        if ($this->providerCallbackTables($provider) !== $tables) { $this->sourceDI->deny('provider_local_callback_table_before_call_mismatch'); }
                        $origin = $this->sourceDI->actualCallbackOrigin($api, null, $callback, $provider);
                        $previous = $this->activeCallbackFrame;
                        $this->activeCallbackFrame = (object) ['original' => $callback, 'origin' => $origin, 'receiver' => $provider];
                        try {
                            $this->assertHelperReady(); $this->sourceDI->beforeCallable($callback, $defaultMethod);
                            return $this->registrationScope->run($this->writerKey, $provider::class, 'callback', fn () => parent::call($callback, $parameters, $defaultMethod));
                        } finally { $this->activeCallbackFrame = $previous; $this->assertDIIntegrity(); }
                    }
                }
            }
        }
        if ($callback instanceof \Closure) {
            $this->callbackAdmission->assertCallable($callback);
            $this->bindingAdmission->assertCallable($callback);
            foreach ($this->extenderLedger as $extenders) {
                foreach ($extenders as $extender) {
                    if ($this->sourceDI->sameClosureSite($callback, $extender)) { $this->sourceDI->deny('private_extender_direct_call_not_admitted'); }
                }
            }
        }
        $this->assertHelperReady();
        $this->sourceDI->beforeCallable($callback, $defaultMethod);
        return parent::call($callback, $parameters, $defaultMethod);
    }

    public function bind($abstract, $concrete = null, $shared = false)
    {
        if ($this->intrinsicTicket !== null) {
            $ticket = $this->intrinsicTicket;
            $this->intrinsicTicket = null;
            if ($abstract !== 'env' || ! $concrete instanceof \Closure || $shared !== false
                || $this->environmentFrame !== $ticket->frame) { $this->sourceDI->deny('intrinsic_binding_ticket_mismatch'); }
            $origin = $this->sourceDI->origin('bind', 'env', 'configuration_bootstrap',
                debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0], $concrete, 'Illuminate\\Container\\Container::offsetSet');
            if ((new \ReflectionFunction($concrete))->getStaticVariables() !== ['value' => $ticket->value]) {
                $this->sourceDI->deny('intrinsic_binding_capture_mismatch');
            }
            $this->bindingAdmission->sourceValue($this->writerKey, $concrete, $ticket->value, $origin);
            return parent::bind($abstract, $concrete, false);
        }
        if ($this->bindingTicket !== null) {
            $this->bindingAdmission->relay($this->writerKey, $this->bindingTicket, $abstract, $concrete,
                'Illuminate\\Container\\Container::singleton', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
            return parent::bind($abstract, $concrete, $shared);
        }
        $this->installBinding('bind', $abstract, $concrete, $shared ? 'shared' : 'transient', $this->bindingCaller());
    }

    public function singleton($abstract, $concrete = null)
    {
        if ($this->bindingTicket !== null) {
            $this->bindingAdmission->relay($this->writerKey, $this->bindingTicket, $abstract, $concrete,
                'Illuminate\\Container\\Container::scoped', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
            return parent::singleton($abstract, $concrete);
        }
        $this->installBinding('singleton', $abstract, $concrete, 'shared', $this->bindingCaller());
    }

    public function scoped($abstract, $concrete = null)
    {
        $this->installBinding('scoped', $abstract, $concrete, 'scoped', $this->bindingCaller());
    }

    private function bindingCaller(): array
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 4);
        return ($trace[1] ?? []) + ['frame' => $trace[2] ?? []];
    }

    private function installBinding(string $api, mixed $abstract, mixed $concrete, string $lifetime, array $caller): void
    {
        $caller['api'] = $api;
        if ($this->registrationScope->phase() === 'register') {
            if ($this->activeProvider === null || $this->activeProvider::class !== $this->registrationScope->current()) {
                $this->sourceDI->deny('binding_actual_provider_frame_missing');
            }
            if ($concrete instanceof \Closure && ($receiver = (new \ReflectionFunction($concrete))->getClosureThis()) !== null
                && $receiver !== $this->activeProvider) { $this->sourceDI->deny('binding_provider_receiver_mismatch'); }
        }
        $ticket = $this->bindingAdmission->prepareRegistration($this->writerKey, $this->registrationScope, $abstract, $concrete, $lifetime, $caller, $this->activeProvider ?? ($this->builderActive ? $this->runtimeBuilder : null),
            $this->builderActive ? 'builder_init' : $this->registrationScope->phase());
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
        if ($this->activeProvider === null || (new \ReflectionFunction($closure))->getClosureThis() !== $this->activeProvider) {
            $this->sourceDI->deny('extender_actual_provider_receiver_mismatch');
        }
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
        if (($origin = $this->activeProvider ?? ($this->builderActive ? $this->runtimeBuilder : null)) !== null
            && $this->recordBindings->match('alias', $abstract, $alias, 'transient', $origin,
                $this->builderActive ? 'builder_init' : ($this->registrationScope->phase() ?? ''), $this->bindingCaller()) === null) {
            $this->sourceDI->deny('selected_alias_record_missing');
        }
        $this->bindingAdmission->prepareAlias($abstract, $alias);
        parent::alias($abstract, $alias);
        $this->bindingAdmission->commitAlias($this->writerKey, $abstract, $alias);
        $this->assertDIIntegrity();
    }

    public function offsetSet($offset, $value): void
    {
        $this->assertDIIntegrity();
        $frame = $this->environmentFrame;
        if ($frame === null || $frame->assigned || $offset !== 'env' || ! is_string($value)
            || $this->bound('env') || $this->resolved('env')) { $this->sourceDI->deny('intrinsic_environment_assignment_not_admitted'); }
        $this->sourceDI->sourceCall('Illuminate\\Foundation\\Application::detectEnvironment',
            '$this[\'env\']', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        $frame->assigned = true;
        $bindings = $this->bindings; $resolved = $this->resolved; $instances = $this->instances; $aliases = $this->aliases;
        $this->intrinsicTicket = (object) ['frame' => $frame, 'value' => $value];
        try {
            parent::offsetSet($offset, $value);
            if ($this->intrinsicTicket !== null) { $this->sourceDI->deny('intrinsic_binding_ticket_not_consumed'); }
            $this->assertDIIntegrity();
        } catch (\Throwable $error) {
            $this->bindings = $bindings; $this->resolved = $resolved; $this->instances = $instances; $this->aliases = $aliases;
            $this->bindingAdmission->abortSourceValue($this->writerKey);
            throw $error;
        } finally { $this->intrinsicTicket = null; }
    }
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
        if ($force) {
            if ($this->activeCallbackFrame === null || $this->activeCallbackFrame->receiver !== $this->runtimeBuilder
                || ($this->activeCallbackFrame->origin['registration']['symbol'] ?? null) !== 'Illuminate\\Foundation\\Configuration\\ApplicationBuilder::withRouting'
                || $provider !== \Illuminate\Foundation\Support\Providers\RouteServiceProvider::class) {
                $this->sourceDI->deny('forced_provider_registration_not_admitted');
            }
            $this->sourceDI->sourceCall('Illuminate\\Foundation\\Configuration\\ApplicationBuilder::withRouting',
                '$this->app->register(AppRouteServiceProvider::class, force: true)', debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        }
        $class = is_string($provider) ? $provider : $provider::class;
        $this->composition->requireProvider($class);
        $this->assertHelperReady();

        return $this->registrationScope->run($this->writerKey, $class, 'register', function () use ($provider, $class, $force) {
            $this->sourceDI->beforeClass($class);
            $this->sourceDI->classEntry(ServiceProvider::class);
            $actual = (! $force ? $this->getProvider($provider) : null) ?? (is_string($provider) ? $this->resolveProvider($provider) : $provider);
            if (! $actual instanceof ServiceProvider || (new \ReflectionProperty(ServiceProvider::class, 'app'))->getValue($actual) !== $this) {
                $this->sourceDI->deny('provider_selected_application_identity_mismatch');
            }
            $this->recordBindings->providerProperties($actual);
            $newProvider = $this->getProvider($actual) !== $actual;
            if ($newProvider && $this->providerCallbackTables($actual) !== ['booting' => [], 'booted' => []]) {
                $this->sourceDI->deny('provider_callback_state_before_registration_not_empty');
            }
            $previous = $this->activeProvider;
            $this->activeProvider = $actual;
            try {
                $registered = parent::register($actual, $force);
                $this->captureProviderCallbacks($registered);
            }
            finally { $this->activeProvider = $previous; }
            if ($class === $this->deferredClass) { $this->deferredProvider = $registered; }
            $this->assertDIIntegrity();
            $this->compositionTrace->record('providers', ['class' => $class, 'phase' => 'register']);

            return $registered;
        });
    }

    protected function markAsRegistered($provider)
    {
        if (! $provider instanceof ServiceProvider || $this->activeProvider !== $provider
            || $this->registrationScope->phase() !== 'register' || $this->registrationScope->current() !== $provider::class) {
            $this->sourceDI->deny('provider_commit_private_origin_missing');
        }
        $this->sourceDI->sourceCall('Illuminate\\Foundation\\Application::register', '$this->markAsRegistered($provider)',
            debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
        parent::markAsRegistered($provider);
        $this->providerLedger[$provider::class] = $provider;
    }

    private function providerCallbackTables(ServiceProvider $provider): array
    {
        return ['booting' => (new \ReflectionProperty(ServiceProvider::class, 'bootingCallbacks'))->getValue($provider),
            'booted' => (new \ReflectionProperty(ServiceProvider::class, 'bootedCallbacks'))->getValue($provider)];
    }

    private function captureProviderCallbacks(ServiceProvider $provider): void
    {
        $tables = $this->providerCallbackTables($provider);
        foreach ($tables as $api => $callbacks) {
            foreach ($callbacks as $callback) {
                if (! $callback instanceof \Closure || (new \ReflectionFunction($callback))->getClosureThis() !== $provider) {
                    $this->sourceDI->deny('provider_local_callback_receiver_mismatch');
                }
                $this->sourceDI->actualCallbackOrigin($api, null, $callback, $provider);
            }
        }
        $this->providerCallbacks ??= new \WeakMap;
        if (isset($this->providerCallbacks[$provider]) && $this->providerCallbacks[$provider] !== $tables) {
            $this->sourceDI->deny('provider_local_callback_table_changed');
        }
        $this->providerCallbacks[$provider] = $tables;
    }

    protected function bootProvider(ServiceProvider $provider)
    {
        if (! isset($this->providerCallbacks[$provider]) && $this->activeProvider === $provider
            && $this->registrationScope->phase() === 'register' && $this->getProvider($provider) === $provider) {
            $this->captureProviderCallbacks($provider);
        }
        if (! isset($this->providerCallbacks[$provider]) || $this->providerCallbacks[$provider] !== $this->providerCallbackTables($provider)) {
            $this->sourceDI->deny('provider_local_callback_identity_before_boot_mismatch');
        }
        $this->registrationScope->run($this->writerKey, $provider::class, 'boot', function () use ($provider): void {
            $previous = $this->activeProvider; $this->activeProvider = $provider;
            try { parent::bootProvider($provider); }
            finally { $this->activeProvider = $previous; }
            $this->compositionTrace->record('providers', ['class' => $provider::class, 'phase' => 'boot']);
        });
    }

    public function booting($callback)
    {
        $this->installCallback('booting', null, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function booted($callback)
    {
        $this->installCallback('booted', null, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function registered($callback) { $this->installCallback('registered', null, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]); }

    public function beforeResolving($abstract, ?\Closure $callback = null)
    {
        $this->installCallback('beforeResolving', $abstract, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function resolving($abstract, ?\Closure $callback = null)
    {
        $this->installCallback('resolving', $abstract, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function afterResolving($abstract, ?\Closure $callback = null)
    {
        $this->installCallback('afterResolving', $abstract, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function rebinding($abstract, \Closure $callback)
    {
        return $this->installCallback('rebinding', $abstract, $callback, debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]);
    }

    public function refresh($abstract, $target, $method) { $this->sourceDI->deny('refresh_callback_origin_not_admitted'); }

    public function registerDeferredProvider($provider, $service = null)
    {
        if (! is_string($provider) || $this->deferredClass !== null) { $this->sourceDI->deny('deferred_registration_origin_mismatch'); }
        $this->composition->requireProvider($provider);
        $this->sourceDI->beforeClass($provider);
        $this->deferredClass = $provider;
        try { return parent::registerDeferredProvider($provider, $service); }
        finally { $this->deferredClass = null; $this->deferredProvider = null; }
    }

    private function installCallback(string $api, mixed $abstract, mixed $callback, array $caller): mixed
    {
        $this->assertDIIntegrity();
        if ((! is_string($abstract) && $abstract !== null) || ! $callback instanceof \Closure) {
            $this->sourceDI->deny('callback_shape_not_admitted');
        }
        $provider = $this->registrationScope->current();
        $phase = $this->registrationScope->phase();
        $symbol = null;
        $table = $api.'Callbacks';
        if ($this->constructorActive && $api === 'afterResolving' && in_array($abstract, ['auth', 'view.engine.resolver'], true)) {
            $symbol = self::class.'::__construct'; $provider = self::class; $phase = 'runtime_init';
        } elseif ($this->constructorActive && $api === 'beforeResolving' && in_array($abstract,
            ['queue', 'queue.worker', 'queue.listener', 'queue.connection', \Illuminate\Queue\QueueManager::class,
                \Illuminate\Queue\Worker::class, \Illuminate\Queue\Listener::class, \Illuminate\Queue\SyncQueue::class], true)) {
            $symbol = self::class.'::__construct'; $provider = self::class; $phase = 'runtime_init';
        } elseif ($api === 'resolving' && $abstract === \Illuminate\Log\Context\Repository::class
            && $phase === 'register' && $provider === \Illuminate\Log\Context\ContextServiceProvider::class && $this->runningInConsole()) {
            $symbol = $provider.'::register';
        } elseif ($api === 'booting' && $abstract === null && $this->deferredProvider !== null) {
            if ((new \ReflectionFunction($callback))->getStaticVariables() !== ['instance' => $this->deferredProvider]
                || $this->getProvider($this->deferredProvider::class) !== $this->deferredProvider) {
                $this->sourceDI->deny('deferred_provider_callback_capture_mismatch');
            }
            $symbol = 'Illuminate\\Foundation\\Application::registerDeferredProvider';
            $provider = $this->deferredProvider::class; $phase = 'deferred_registration';
        } elseif ($api === 'rebinding' && $abstract === 'request'
            && ($this->bindingAdmission->activeFactoryRecipe()['id'] ?? null) === 'di.base.recipe.08') {
            $symbol = 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator';
            $provider = \Illuminate\Routing\RoutingServiceProvider::class; $phase = 'active_factory'; $table = 'reboundCallbacks';
        } elseif ($api === 'rebinding' && $abstract === 'routes' && $this->activeExtender !== null) {
            $symbol = 'Illuminate\\Routing\\RoutingServiceProvider::registerUrlGenerator';
            $provider = \Illuminate\Routing\RoutingServiceProvider::class; $phase = 'active_extender'; $table = 'reboundCallbacks';
        }
        $selectedOrigin = null;
        $genericReceiver = $this->activeProvider ?? ($this->builderActive ? $this->runtimeBuilder : null);
        if ($symbol === null && $genericReceiver !== null && in_array($api, ['beforeResolving', 'resolving', 'afterResolving', 'rebinding', 'booting', 'booted', 'registered'], true)) {
            if ((new \ReflectionFunction($callback))->getClosureThis() !== $genericReceiver) { $this->sourceDI->deny('selected_callback_receiver_mismatch'); }
            $originCaller = $caller;
            if ($api === 'afterResolving' && $genericReceiver instanceof ServiceProvider
                && ($caller['file'] ?? null) === $this->basePath().'/vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php') {
                $trace = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 4);
                if (($trace[2]['object'] ?? null) !== $genericReceiver || ($trace[2]['function'] ?? null) !== 'callAfterResolving') {
                    $this->sourceDI->deny('provider_callback_helper_actual_receiver_mismatch');
                }
                $this->sourceDI->sourceCall('Illuminate\\Support\\ServiceProvider::callAfterResolving', '$this->app->afterResolving($name, $callback)', $caller);
                $originCaller = $trace[2];
            }
            $selectedOrigin = $this->sourceDI->actualCallbackOrigin($api, $abstract, $callback, $genericReceiver, $originCaller);
            $symbol = $selectedOrigin['registration']['symbol'];
            $provider = $genericReceiver::class; $phase = $this->builderActive ? 'builder_init' : $this->registrationScope->phase();
            if ($api === 'rebinding') { $table = 'reboundCallbacks'; }
        }
        if ($symbol === null || $provider === null || $phase === null) { $this->sourceDI->deny('callback_origin_not_admitted'); }
        $receiver = (new \ReflectionFunction($callback))->getClosureThis();
        $expectedReceiver = match ($phase) {
            'runtime_init', 'deferred_registration' => $this,
            'register', 'boot', 'callback' => $this->activeProvider,
            'builder_init' => $this->runtimeBuilder,
            'active_factory', 'active_extender' => $this->getProvider(\Illuminate\Routing\RoutingServiceProvider::class),
            default => null,
        };
        if ($expectedReceiver === null || $receiver !== $expectedReceiver) { $this->sourceDI->deny('callback_actual_receiver_identity_mismatch'); }
        $origin = $selectedOrigin ?? $this->sourceDI->origin($api, $abstract, $phase, $caller, $callback, $symbol);
        if ($phase === 'active_factory' && $origin['recipe_id'] !== 'di.base.recipe.08') {
            $this->sourceDI->deny('callback_factory_recipe_origin_mismatch');
        }
        $wrapper = function (...$arguments) use ($callback, $provider, $table, $origin, $receiver): mixed {
            $this->assertHelperReady();
            $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];
            [$symbol, $literal] = match ($table) {
                'beforeResolvingCallbacks' => ['Illuminate\\Container\\Container::fireBeforeCallbackArray', '$callback($abstract, $parameters, $this)'],
                'resolvingCallbacks', 'afterResolvingCallbacks' => ['Illuminate\\Container\\Container::fireCallbackArray', '$callback($object, $this)'],
                'reboundCallbacks' => ['Illuminate\\Container\\Container::rebound', '$callback($this, $instance)'],
                'bootingCallbacks', 'registeredCallbacks' => ['Illuminate\\Foundation\\Application::fireAppCallbacks', '$callbacks[$index]($this)'],
                'bootedCallbacks' => ($this->isBooted() && $this->sourceDI->isSourceCall('Illuminate\\Foundation\\Application::booted', '$callback($this)', $caller))
                    ? ['Illuminate\\Foundation\\Application::booted', '$callback($this)']
                    : ['Illuminate\\Foundation\\Application::fireAppCallbacks', '$callbacks[$index]($this)'],
            };
            $this->sourceDI->sourceCall($symbol, $literal, $caller);
            [$count, $appArgument] = match ($table) {
                'beforeResolvingCallbacks' => [3, 2],
                'resolvingCallbacks', 'afterResolvingCallbacks' => [2, 1],
                'reboundCallbacks' => [2, 0],
                'bootingCallbacks', 'bootedCallbacks', 'registeredCallbacks' => [1, 0],
            };
            if (count($arguments) !== $count || $arguments[$appArgument] !== $this) {
                $this->sourceDI->deny('callback_invocation_selected_app_mismatch');
            }
            $previousCallback = $this->activeCallbackFrame; $previousProvider = $this->activeProvider;
            $this->activeCallbackFrame = (object) ['original' => $callback, 'origin' => $origin, 'receiver' => $receiver];
            if ($receiver instanceof ServiceProvider) { $this->activeProvider = $receiver; }
            try {
                return $this->registrationScope->run($this->writerKey, $provider, 'callback', fn () => $callback(...$arguments));
            } finally {
                $this->activeCallbackFrame = $previousCallback; $this->activeProvider = $previousProvider; $this->assertDIIntegrity();
            }
        };
        // Rebinding may resolve immediately. Commit before the parent can make or invoke anything.
        $this->callbackAdmission->append($this->writerKey, $table, $abstract === null ? null : $this->getAlias($abstract), $callback, $wrapper, $origin);
        return match ($api) {
            'beforeResolving' => parent::beforeResolving($abstract, $wrapper),
            'resolving' => parent::resolving($abstract, $wrapper),
            'afterResolving' => parent::afterResolving($abstract, $wrapper),
            'rebinding' => parent::rebinding($abstract, $wrapper),
            'booting' => parent::booting($wrapper),
            'booted' => parent::booted($wrapper),
            'registered' => parent::registered($wrapper),
        };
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
