<?php

declare(strict_types=1);

namespace RuntimeAdmissionTests;

use App\Runtime\ClosedPackageManifest;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\PackageManifest;
use Illuminate\Log\LogManager;
use Illuminate\Log\Context\Repository;

function bindingCases(callable $fresh, callable $check, callable $denied): void
{
    $app = $fresh();
    $check(count($app->getBindings()) === 16, 'all18_recipes_two_replacements');
    $check($app->make('events') instanceof Dispatcher, 'framework.events');
    $check($app->make('log') instanceof LogManager, 'framework.log');
    $check($app->make(PackageManifest::class) instanceof ClosedPackageManifest, 'runtime.PackageManifest_replacement');
    $check($app->make('router') instanceof \App\Runtime\RuntimeRouter, 'runtime.router_replacement');
    $check($app->make(Repository::class) instanceof Repository, 'framework.scoped_class_wrapper');
    $repository = $app->make(Repository::class);
    $check($app->make(Repository::class) === $repository, 'framework.scoped_reuse');
    $app->forgetScopedInstances();
    $check($app->make(Repository::class) !== $repository, 'framework.scoped_new_after_forget');
    $app->instance('request', new \Illuminate\Http\Request);
    $check($app->make('url') instanceof \Illuminate\Routing\UrlGenerator, 'framework.exact_url_extender');
    $extenders = (new \ReflectionProperty($app, 'extenders'))->getValue($app);
    $denied('extender.direct_build', fn () => $app->build($extenders['url'][0]));
    $denied('extender.wrong_site_and_resolved', fn () => $app->extend('url', function () { ++Factory::$effects; }));
    $denied('extender.wrong_key', fn () => $app->extend('other', function () { ++Factory::$effects; }));
    $denied('extender.removal', fn () => $app->forgetExtenders('url'));
    $app->alias('events', 'events.alias');
    $check($app->make('events.alias') === $app->make('events'), 'ordinary_binding_alias');
    $before = Factory::$effects;
    $denied('build.direct_original_binding', fn () => $app->build($app->getBindings()['events']['concrete']));
    $denied('build.unregistered', fn () => $app->build(function () { ++Factory::$effects; }));
    $check(Factory::$effects === $before, 'build.direct_zero_effects');
    $denied('binding.raw', fn () => $app->bind('unknown', function () { ++Factory::$effects; }));
    $denied('binding.raw_abstract_closure', fn () => $app->bind(function (): \stdClass { ++Factory::$effects; return new \stdClass; }));
    $denied('binding.scoped_pre_mutation', fn () => $app->scoped('unknown', function () { ++Factory::$effects; }));
    $denied('binding.bindIf_existing_noop', fn () => $app->bindIf('events', function () { ++Factory::$effects; }));
    $denied('binding.extend', fn () => $app->extend('events', function () { ++Factory::$effects; }));
    $denied('binding.instance_recorded', fn () => $app->instance('events', new \stdClass));
    $denied('binding.offsetSet', fn () => $app->offsetSet('events', function () { ++Factory::$effects; }));
    $denied('binding.flush', fn () => $app->flush());
    $app->assertDIIntegrity();
    $app->register(FixtureProvider::class);
    $check($app->make('test.outer') === 'inner', 'permit.nested_resolution');
    foreach (['self', 'cross'] as $kind) {
        $denied('permit.factory_'.$kind, fn () => $app->make('test.'.$kind));
        $check($app->make('test.inner') === 'inner', 'permit.cleanup_'.$kind);
    }
    try { $app->makeWith('test.throw', ['bad' => true]); throw new \LogicException('Expected exception.'); }
    catch (\RuntimeException $e) { $check($e->getMessage() === 'fixture exception', 'permit.throw'); }
    $check($app->build(TransferTarget::class)->container === null, 'permit.parameter_frame_restored');
    $shared = $app->make('test.shared');
    $check($app->make('test.shared') === $shared, 'permit.shared_instance_reuse');
    $tampered = $fresh();
    $property = new \ReflectionProperty($tampered, 'extenders');
    $property->setValue($tampered, []);
    $denied('extender.whole_table_tamper', fn () => $tampered->make('events'));
    $app = $fresh(); $app->register(FixtureProvider::class);
    $app->beforeResolving('test.inner', function () use ($app): void { $app->build($app->getBindings()['test.inner']['concrete']); });
    $before = Factory::$effects;
    $denied('permit.beforeResolving_cannot_steal', fn () => $app->make('test.inner'));
    $check(Factory::$effects === $before, 'permit.beforeResolving_zero_effects');
}
