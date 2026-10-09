<?php

declare(strict_types=1);

namespace RuntimeSourceExpressionTests;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\LoadRuntimeConfiguration;
use App\Runtime\RuntimeApplication;
use App\Runtime\RuntimeSelection;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Events\EventServiceProvider;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\RegisterFacades;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Foundation\Providers\FormRequestServiceProvider;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider;
use Illuminate\Queue\Listener;
use Illuminate\Queue\QueueManager;
use Illuminate\Queue\SyncQueue;
use Illuminate\Queue\Worker;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\AggregateServiceProvider;

#[Table('source_expression_mechanism')]
final class MetadataDefaultTarget
{
    public function __construct(public ?\Illuminate\Contracts\Container\Container $container = null,
        public string $label = 'default') {}
}

final class AfterCommitProbe implements ShouldDispatchAfterCommit {}

function run(array $receipt, bool $console = true, bool $cached = true): void
{
    $cases = [];
    $effects = 0;
    $check = static function (bool $condition, string $id) use (&$cases): void {
        if (! $condition) {
            throw new \LogicException('FAIL '.$id);
        }
        $cases[$id] = 'PASS';
    };
    $denied = static function (string $id, callable $callback) use ($check): void {
        try {
            $callback();
            throw new \LogicException('Missing denial '.$id);
        } catch (CapabilityUnavailable $error) {
            $check($error->operation === 'runtime.di.contextual.registration', $id);
        }
    };
    $fresh = static fn (): RuntimeApplication => new RuntimeApplication($receipt['base_path'], new RuntimeSelection($receipt));
    $property = static fn (object|string $object, string $name): \ReflectionProperty => new \ReflectionProperty($object, $name);
    $denied('global.cold_getter_before_construction', fn () => RuntimeApplication::getInstance());
    $denied('configure.before_construction', fn () => RuntimeApplication::configure());
    $app = $fresh();
    $ordinary = $app->make(MetadataDefaultTarget::class);
    $check($ordinary->container === $app && $ordinary->label === 'default', 'ordinary.metadata_bound_nullable_and_default_preserved');
    $check($app->makeWith(MetadataDefaultTarget::class, ['label' => 'named'])->label === 'named', 'ordinary.named_parameter_preserved');
    $check(RuntimeApplication::getInstance() === $app && \app() === $app, 'global.actual_parent_helper_warm_identity');
    $check(\app('app') === $app && \app('path.base') === $app->basePath(), 'global.helper_virtual_make_identity');
    $denied('global.second_setter', fn () => RuntimeApplication::setInstance($app));
    $denied('global.null_setter', fn () => RuntimeApplication::setInstance());
    $denied('global.foreign_setter', fn () => RuntimeApplication::setInstance(new Container));
    $check($property($app, 'constructorToken')->getValue($app) === null && ! $property($app, 'constructorActive')->getValue($app), 'global.constructor_finally_cleanup');
    $check(count($app->getBindings()) === 16, 'binding.18_recipes_2_replacements_before_environment');
    $check($app->currentEnvironmentIs('mechanism') === false, 'environment.checked_empty_noninvoking');
    $check($app->hasMethodBinding('anything') === false, 'method_binding.checked_empty_lookup');
    $callback = static function () use (&$effects): void {
        $effects++;
    };
    $denied('method_binding.pre_storage', fn () => $app->bindMethod('anything', $callback));
    $denied('method_binding.pre_invoke', fn () => $app->callMethodBinding('anything', new \stdClass));
    foreach (['beforeResolving', 'resolving', 'afterResolving', 'rebinding'] as $api) {
        $denied('callbacks.unknown_'.$api, fn () => $app->$api('anything', $callback));
    }
    foreach (['registered', 'booting', 'booted'] as $api) {
        $denied('callbacks.unknown_'.$api, fn () => $app->$api($callback));
    }
    $denied('callbacks.global_before', fn () => $app->beforeResolving($callback));
    $denied('callbacks.global_resolving', fn () => $app->resolving($callback));
    $denied('callbacks.global_after', fn () => $app->afterResolving($callback));
    $queue = $property($app, 'callbackAdmission')->getValue($app);
    $originals = $property($queue, 'originals')->getValue($queue);
    $queueClosures = [];
    foreach ($originals as $entry) {
        if ($entry['origin']['api'] === 'beforeResolving') {
            $queueClosures[] = $entry['original'];
        }
    }
    $denied('callbacks.private_original_call_before_effect', fn () => $app->call($queueClosures[0]));
    $denied('callbacks.cloned_private_original_call_before_effect', fn () => $app->call($queueClosures[0]->bindTo($app)));
    $denied('callbacks.private_wrapper_call_before_effect', fn () => $app->call($originals[0]['wrapper']));
    $denied('binding.private_original_call_before_effect', fn () => $app->call($app->getBindings()['events']['concrete']));
    try {
        serialize($property($app, 'instanceSeal')->getValue($app));
        throw new \LogicException('Serializable seal.');
    } catch (\Exception $error) {
        $check(str_contains($error->getMessage(), 'Closure'), 'global.actual_instance_seal_nonserializable');
    }
    $check(count($queueClosures) === 8 && count(array_unique(array_map(spl_object_id(...), $queueClosures))) === 8, 'callbacks.eight_distinct_original_queue_objects');
    foreach (['queue', 'queue.worker', 'queue.listener', 'queue.connection', QueueManager::class,
        Worker::class, Listener::class, SyncQueue::class] as $key) {
        try {
            $app->make($key);
            throw new \LogicException('Queue denial missing.');
        } catch (CapabilityUnavailable $error) {
            $check($error->operation === 'community.queue.delivery' && $error->reason === 'B1_JSON_dispatcher_pending', 'queue.envelope.'.$key);
        }
    }
    $denied('environment.arbitrary_detector_pre_effect', fn () => $app->detectEnvironment($callback));
    $denied('environment.arbitrary_resolver_pre_storage', fn () => $app->resolveEnvironmentUsing($callback));
    $denied('environment.null_resolver', fn () => $app->resolveEnvironmentUsing(null));
    $denied('environment.static_configuration_pre_mutation', fn () => LoadRuntimeConfiguration::alwaysUse($callback));
    $denied('environment.unproduced_bootstrapper_before_config', fn () => (new LoadRuntimeConfiguration)->bootstrap($app));
    $bootstrapper = $app->make(LoadConfiguration::class);
    $check($bootstrapper instanceof LoadRuntimeConfiguration, 'environment.real_recipe17_class_wrapper');
    $bootstrapper->bootstrap($app);
    $expectedEnvironment = $cached ? 'mechanism' : 'testing';
    $check($app->make('config_loaded_from_cache') === $cached && $app->make('config') instanceof Repository, 'environment.real_parent_cached_uncached_repository');
    $check($app->make('env') === $expectedEnvironment && $app->make('env') === $expectedEnvironment, 'environment.real_scalar_arrow_transient_resolution');
    $check($app->currentEnvironmentIs($expectedEnvironment) === true && $app->currentEnvironmentIs(['other', $expectedEnvironment]) === true && $app->currentEnvironmentIs('other') === false, 'environment.bound_variadic_actual_parent_invocation');
    $binding = $app->getBindings()['env'];
    $check($binding['shared'] === false && (new \ReflectionFunction($binding['concrete']))->getStaticVariables() === ['value' => $expectedEnvironment], 'environment.original_parent_capture_and_lifetime');
    $ledger = $property($app, 'bindingAdmission')->getValue($app);
    $entries = $property($ledger, 'ledger')->getValue($ledger);
    $check($entries['env']['kind'] === 'source_value' && ! isset($entries['env']['recipe']), 'environment.source_value_is_not_19th_recipe');
    $check($ledger->activeFactoryRecipe() === null, 'environment.no_factory_permission');
    $denied('environment.direct_original_arrow_call', fn () => $app->call($binding['concrete']));
    $denied('environment.cloned_original_arrow_call', fn () => $app->call($binding['concrete']->bindTo($app)));
    $denied('environment.direct_original_arrow_build', fn () => $app->build($binding['concrete']));
    $denied('environment.duplicate_setup_before_config', fn () => $bootstrapper->bootstrap($app));
    $check($property($app, 'environmentFrame')->getValue($app) === null && $property($app, 'intrinsicTicket')->getValue($app) === null
        && $property($app, 'environmentSetup')->getValue($app) === null && $app->registrationScope->phase() === null
        && $property($ledger, 'frames')->getValue($ledger) === [] && $property($ledger, 'claims')->getValue($ledger) === [], 'environment.frames_claims_tickets_finally_clean');
    (new SetRequestForConsole)->bootstrap($app);
    $url = $app->make('url');
    $check($url instanceof UrlGenerator, 'routing.actual_recipe08_and_original_extender');
    $check(array_keys($property($app, 'reboundCallbacks')->getValue($app)) === ['request', 'routes'], 'routing.both_committed_callback_origins');
    (new SetRequestForConsole)->bootstrap($app);
    $check($app->make('url') === $url, 'routing.real_parent_request_rebound_callback');
    $contextCallbacks = $property($app, 'resolvingCallbacks')->getValue($app);
    $check(isset($contextCallbacks[\Illuminate\Log\Context\Repository::class]) === $console, 'context.actual_console_nonconsole_condition');
    $check($app->make(\Illuminate\Log\Context\Repository::class) instanceof \Illuminate\Log\Context\Repository, 'context.real_conditional_repository_resolution');
    if (in_array(CacheServiceProvider::class, $app->selection->composition()['providers'], true)) {
        (new RegisterFacades)->bootstrap($app);
        \Illuminate\Foundation\Support\Providers\EventServiceProvider::disableEventDiscovery();
        foreach ([FilesystemServiceProvider::class, CacheServiceProvider::class, FormRequestServiceProvider::class,
            \Illuminate\Foundation\Support\Providers\EventServiceProvider::class, RouteServiceProvider::class] as $provider) {
            $app->register($provider);
        }
        $check($app->make('cache') instanceof CacheManager && $app->make('cache') === $app->make('cache'), 'source_record.actual_framework_factory_and_shared_identity');
        $sourceEntries = $property($ledger, 'ledger')->getValue($ledger);
        $check($sourceEntries['cache']['kind'] === 'source_record' && ! isset($sourceEntries['cache']['recipe']), 'source_record.actual_discriminated_ledger_no_recipe19');
        $denied('source_record.direct_original_build', fn () => $app->build($app->getBindings()['cache']['concrete']));
        $denied('source_record.direct_original_call', fn () => $app->call($app->getBindings()['cache']['concrete']));
        $denied('source_record.cloned_original_call', fn () => $app->call($app->getBindings()['cache']['concrete']->bindTo($app)));
        $check($ledger->activeFactoryRecipe() === null, 'source_record.no_recipe_permission_after_factory');
    }
    $denied('deferred.duplicate_provider_is_not_captured_registered_instance', fn () => $app->registerDeferredProvider(EventServiceProvider::class));
    $app->registerDeferredProvider(AggregateServiceProvider::class);
    $check(count($property($app, 'bootingCallbacks')->getValue($app)) === 1, 'deferred.actual_captured_registered_provider');
    $app->boot();
    $check($app->registrationScope->phase() === null && $app->isBooted(), 'deferred.actual_parent_callback_and_scope_cleanup');
    $check($effects === 0, 'denials.zero_supplied_callback_effects');
    $check($app->make('events') === $app->make('events'), 'binding.shared_cache_preserved');
    $dispatcher = $app->make('events');
    $check($dispatcher->dispatch(new AfterCommitProbe) === [], 'dispatcher.actual_delayed_transaction_helper_no_database');
    $dispatcherAdmissions = $property($app, 'callbackAdmission')->getValue($app);
    $dispatcherEntries = $property($dispatcherAdmissions, 'dispatcherCallbacks')->getValue($dispatcherAdmissions)[$dispatcher];
    $denied('dispatcher.private_original_call', fn () => $app->call($dispatcherEntries['transactionManagerResolver']['original']));
    $denied('dispatcher.private_wrapper_direct_call', fn () => $dispatcherEntries['transactionManagerResolver']['wrapper']());
    $queueSlot = $property($dispatcher, 'queueResolver');
    $savedQueue = $queueSlot->getValue($dispatcher);
    $queueSlot->setValue($dispatcher, $callback);
    $denied('dispatcher.tampered_field_before_controlled_effect', fn () => $app->make('events'));
    $queueSlot->setValue($dispatcher, $savedQueue);
    $next = $fresh();
    $denied('dispatcher.old_after_genuine_new_constructor_before_helper', fn () => $dispatcher->dispatch(new AfterCommitProbe));
    $app = $fresh();
    $app->alias('events', 'mechanism.events');
    $check($app->make('mechanism.events') === $app->make('events'), 'binding.alias_shared_identity_preserved');
    $app->assertDIIntegrity();
    foreach (['methodBindings', 'beforeResolvingCallbacks', 'globalResolvingCallbacks', 'registeredCallbacks', 'environmentResolver'] as $table) {
        $corrupt = $fresh();
        $prop = $property($corrupt, $table);
        $original = $prop->getValue($corrupt);
        $prop->setValue($corrupt, $table === 'environmentResolver' ? $callback : ['foreign' => $callback]);
        $denied('tamper.whole_'.$table, fn () => $corrupt->make('events'));
        $prop->setValue($corrupt, $original);
        $corrupt->assertDIIntegrity();
    }
    $corrupt = $fresh();
    $global = $property(Container::class, 'instance');
    $global->setValue(null, null);
    $denied('tamper.global_reset_detected_before_child_getter', fn () => RuntimeApplication::getInstance());
    $denied('tamper.global_reset_detected_before_factory_helper', fn () => $corrupt->make('events'));
    $app = $fresh();
    $check(\app() === $app && RuntimeApplication::getInstance() === $app, 'global.subsequent_constructor_last_instance_preserved');
    $bootstrapper = $app->make(LoadConfiguration::class);
    $staticConfig = $property(LoadConfiguration::class, 'alwaysUseConfig');
    $staticConfig->setValue(null, $callback);
    try {
        $denied('tamper.actual_static_configuration_slot_before_parent_effect', fn () => $bootstrapper->bootstrap($app));
        $check(! $app->bound('config') && $effects === 0, 'tamper.static_configuration_zero_parent_or_callback_effects');
    } finally {
        $staticConfig->setValue(null, null);
    }
    if ($console) {
        $savedArgv = $_SERVER['argv'];
        $_SERVER['argv'] = ['mechanism', '--env', ['invalid_scalar']];
        try {
            $denied('environment.actual_detector_non_scalar_pre_bind', fn () => $bootstrapper->bootstrap($app));
        } finally {
            $_SERVER['argv'] = $savedArgv;
        }
        $check(! $app->bound('env') && $property($app, 'environmentFrame')->getValue($app) === null
            && $property($app, 'intrinsicTicket')->getValue($app) === null, 'environment.failed_detector_finally_cleanup');
        $_SERVER['argv'] = ['mechanism', '--env=console-mechanism'];
        try {
            $bootstrapper->bootstrap($app);
        } finally {
            $_SERVER['argv'] = $savedArgv;
        }
        $check($app->make('env') === 'console-mechanism' && $app->currentEnvironmentIs('console-mechanism'), 'environment.actual_console_override_retry');
    }
    $owner = $fresh();
    $ownedBootstrapper = $owner->make(LoadConfiguration::class);
    $foreign = $fresh();
    $denied('provider.actual_foreign_application_before_register', fn () => $foreign->register(new AggregateServiceProvider($owner)));
    $check($property($foreign, 'activeProvider')->getValue($foreign) === null && $foreign->registrationScope->phase() === null, 'provider.actual_frame_finally_cleanup');
    $denied('environment.foreign_produced_bootstrapper_before_config', fn () => $ownedBootstrapper->bootstrap($foreign));
    $bad = $receipt;
    $bad['storage_root'] = [];
    try {
        new RuntimeApplication($receipt['base_path'], new RuntimeSelection($bad));
        throw new \LogicException('Missing constructor failure.');
    } catch (\RuntimeException $error) {
        $check(true, 'global.actual_constructor_failure');
    }
    $failed = $global->getValue();
    if ($failed instanceof RuntimeApplication && $failed !== $app) {
        $check($property($failed, 'constructorToken')->getValue($failed) === null && ! $property($failed, 'constructorActive')->getValue($failed)
            && $property($failed, 'instanceSeal')->getValue($failed) === null, 'global.failed_constructor_pending_token_and_seal_cleanup');
        $denied('global.failed_constructor_child_getter_cold_denial', fn () => RuntimeApplication::getInstance());
    }
    $app = $fresh();
    $check(RuntimeApplication::getInstance() === $app, 'global.constructor_after_failure_preserved');
    $check($effects === 0, 'tamper.zero_supplied_callback_effects');
    echo json_encode(['mode' => 'actual_runtime_mechanism', 'php' => PHP_VERSION, 'running_in_console' => $console, 'cached_config' => $cached, 'case_count' => count($cases), 'cases' => $cases,
        'effects' => $effects, 'recipes' => 18, 'replacements' => 2, 'db' => false, 'product_boot' => false,
        'source_consumer_acceptance' => false], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
}
