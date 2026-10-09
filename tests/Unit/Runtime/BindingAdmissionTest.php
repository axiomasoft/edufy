<?php

declare(strict_types=1);

namespace RuntimeAdmissionTests;

use App\Runtime\ClosedPackageManifest;
use App\Runtime\RuntimeRouter;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Log\LogManager;
use Illuminate\Routing\UrlGenerator;

function bindingCases(callable $fresh, callable $check, callable $denied): void
{
    $app = $fresh();
    $check(count($app->getBindings()) === 16, 'all18_recipes_two_replacements');
    $check($app->make('events') instanceof Dispatcher, 'framework.events');
    $check($app->make('log') instanceof LogManager, 'framework.log');
    $check($app->make(PackageManifest::class) instanceof ClosedPackageManifest, 'runtime.PackageManifest_replacement');
    $check($app->make('router') instanceof RuntimeRouter, 'runtime.router_replacement');
    $check($app->make(Repository::class) instanceof Repository, 'framework.scoped_class_wrapper');
    $repository = $app->make(Repository::class);
    $check($app->make(Repository::class) === $repository, 'framework.scoped_reuse');
    $app->forgetScopedInstances();
    $check($app->make(Repository::class) !== $repository, 'framework.scoped_new_after_forget');
    FixtureValues::request($app);
    $check($app->make('url') instanceof UrlGenerator, 'framework.exact_url_extender');
    $extenders = (new \ReflectionProperty($app, 'extenders'))->getValue($app);
    $denied('extender.direct_build', fn () => $app->build($extenders['url'][0]));
    $denied('extender.wrong_site_and_resolved', fn () => $app->extend('url', function () {
        Factory::$effects++;
    }));
    $denied('extender.wrong_key', fn () => $app->extend('other', function () {
        Factory::$effects++;
    }));
    $denied('extender.removal', fn () => $app->forgetExtenders('url'));
    $app->alias('events', 'events.alias');
    $check($app->make('events.alias') === $app->make('events'), 'ordinary_binding_alias');
    $before = Factory::$effects;
    $denied('build.direct_original_binding', fn () => $app->build($app->getBindings()['events']['concrete']));
    $denied('build.unregistered', fn () => $app->build(function () {
        Factory::$effects++;
    }));
    $check(Factory::$effects === $before, 'build.direct_zero_effects');
    $denied('binding.raw', fn () => $app->bind('unknown', function () {
        Factory::$effects++;
    }));
    $denied('binding.raw_abstract_closure', fn () => $app->bind(function (): \stdClass {
        Factory::$effects++;

        return new \stdClass;
    }));
    $denied('binding.scoped_pre_mutation', fn () => $app->scoped('unknown', function () {
        Factory::$effects++;
    }));
    $denied('binding.bindIf_existing_noop', fn () => $app->bindIf('events', function () {
        Factory::$effects++;
    }));
    $denied('binding.extend', fn () => $app->extend('events', function () {
        Factory::$effects++;
    }));
    $denied('binding.instance_recorded', fn () => $app->instance('events', new \stdClass));
    $denied('binding.offsetSet', fn () => $app->offsetSet('events', function () {
        Factory::$effects++;
    }));
    $denied('binding.flush', fn () => $app->flush());
    $app->assertDIIntegrity();
    $app->register(FixtureProvider::class);
    $check($app->make('test.outer') === 'inner', 'permit.nested_resolution');
    foreach (['self', 'cross'] as $kind) {
        $denied('permit.factory_'.$kind, fn () => $app->make('test.'.$kind));
        $check($app->make('test.inner') === 'inner', 'permit.cleanup_'.$kind);
    }
    try {
        $app->makeWith('test.throw', ['bad' => true]);
        throw new \LogicException('Expected exception.');
    } catch (\RuntimeException $e) {
        $check($e->getMessage() === 'fixture exception', 'permit.throw');
    }
    $check($app->build(TransferTarget::class)->container === null, 'permit.parameter_frame_restored');
    $shared = $app->make('test.shared');
    $check($app->make('test.shared') === $shared, 'permit.shared_instance_reuse');
    $check($app->makeWith('test.shared', ['supplied' => true]) !== $shared && $app->make('test.shared') === $shared, 'instances.named_shared_does_not_replace_cache');
    $check($app->make('app') === $app && $app->make(Container::class) === $app, 'instances.real_parent_base_identity');
    $check($app->make('path.base') === $app->basePath(), 'instances.parent_path_value');
    $check($app->make('config') instanceof \Illuminate\Config\Repository, 'instances.source_proven_config');
    $check($app->make('config_loaded_from_cache') === false, 'instances.real_framework_config_flag');
    $check($app->make('request') instanceof Request, 'instances.real_console_request');
    $ordinary = new Helper;
    FixtureValues::ordinary($app, 'ordinary.value', $ordinary);
    $check($app->make('ordinary.value') === $ordinary, 'instances.indexed_explicit_identity');
    $app->alias('ordinary.value', 'ordinary.alias');
    $replacement = new Helper;
    FixtureValues::ordinary($app, 'ordinary.alias', $replacement);
    $check($app->make('ordinary.alias') === $replacement && $app->make('ordinary.value') === $ordinary, 'instances.ordinary_alias_source_proven_replacement');
    $denied('instances.unproven_value', fn () => $app->instance('ordinary.foreign', new Helper));
    $check(! $app->bound('ordinary.foreign'), 'instances.unproven_pre_mutation');
    $app->alias('events', 'events.first');
    $app->alias('events.first', 'events.second');
    $app->alias('events', 'events.first');
    $check($app->make('events.second') === $app->make('events'), 'alias.first_chain_reuse');
    $aliases = (new \ReflectionProperty($app, 'aliases'))->getValue($app);
    $denied('alias.recorded_retarget', fn () => $app->alias('ordinary.value', 'events.first'));
    $denied('alias.indirect_cycle', fn () => $app->alias('events.second', 'events.first'));
    $denied('instances.recorded_alias_proven_source', fn () => FixtureValues::ordinary($app, 'events.second', $ordinary));
    $check((new \ReflectionProperty($app, 'aliases'))->getValue($app) === $aliases, 'alias.denials_before_parent_mutation');
    $app->assertDIIntegrity();
    $app->forgetInstance('events');
    $check($app->make('events.second') instanceof Dispatcher, 'instances.forget_binding_recreate_through_alias');
    $app->forgetInstance('ordinary.value');
    FixtureValues::ordinary($app, 'ordinary.value', $ordinary);
    $check($app->make('ordinary.value') === $ordinary, 'instances.explicit_forget_reuse');
    foreach (['pre_factory', 'post_factory', 'extra_key', 'remove_key', 'null_value'] as $kind) {
        $corrupt = $fresh();
        if ($kind === 'post_factory') {
            $corrupt->make('events');
        }
        $property = new \ReflectionProperty($corrupt, 'instances');
        $instances = $property->getValue($corrupt);
        if ($kind === 'remove_key') {
            unset($instances['app']);
        } else {
            $instances[$kind === 'extra_key' ? 'unrecorded.value' : 'events'] = $kind === 'null_value' ? null : new Helper;
        }
        $property->setValue($corrupt, $instances);
        $denied('instances.whole_cache_'.$kind, fn () => $corrupt->assertDIIntegrity());
        $denied('instances.return_foreign_'.$kind, fn () => $corrupt->make('events'));
    }
    $corrupt = $fresh();
    $property = new \ReflectionProperty($corrupt, 'bindings');
    $bindings = $property->getValue($corrupt);
    $bindings['events']['untrusted'] = true;
    $property->setValue($corrupt, $bindings);
    $denied('binding.row_extra_key', fn () => $corrupt->make('events'));
    $corrupt = $fresh();
    $corrupt->register(FixtureProvider::class);
    Factory::$corruptCache = true;
    try {
        $denied('instances.factory_cache_tamper', fn () => $corrupt->make('test.shared'));
    } finally {
        Factory::$corruptCache = false;
    }
    $corrupt = $fresh();
    $corrupt->register(FixtureProvider::class);
    $denied('callbacks.unproven_after_before_append', fn () => $corrupt->afterResolving('test.shared', function ($value, $app): void {
        $property = new \ReflectionProperty($app, 'instances');
        $instances = $property->getValue($app);
        $instances['test.shared'] = new Helper;
        $property->setValue($app, $instances);
    }));
    $control = $fresh();
    $control->register(FixtureProvider::class);
    $callbackValue = null;
    $denied('callbacks.unproven_after_nested_before_append', fn () => $control->afterResolving('test.shared', function ($value, $app) use (&$callbackValue): void {
        $callbackValue = $app->make('test.shared');
    }));
    $check($control->make('test.shared') !== null && $callbackValue === null, 'callbacks.unproven_after_zero_effects');
    $control->forgetInstances();
    $check($control->make('events') instanceof Dispatcher, 'instances.whole_forget_recreate');
    $corrupt = $fresh();
    $property = new \ReflectionProperty($corrupt, 'aliases');
    $aliases = $property->getValue($corrupt);
    $aliases['foreign.alias'] = 'events';
    $property->setValue($corrupt, $aliases);
    $denied('alias.whole_graph_tamper', fn () => $corrupt->make('foreign.alias'));
    $tampered = $fresh();
    $property = new \ReflectionProperty($tampered, 'extenders');
    $property->setValue($tampered, []);
    $denied('extender.whole_table_tamper', fn () => $tampered->make('events'));
    $app = $fresh();
    $app->register(FixtureProvider::class);
    $denied('callbacks.unproven_before_before_append', fn () => $app->beforeResolving('test.inner', function () use ($app): void {
        $app->build($app->getBindings()['test.inner']['concrete']);
    }));
    $before = Factory::$effects;
    $check($app->make('test.inner') === 'inner', 'permit.beforeResolving_cannot_steal');
    $check(Factory::$effects === $before, 'permit.beforeResolving_zero_effects');
}
