<?php

declare(strict_types=1);

namespace RuntimeAdmissionTests;

use App\Runtime\CapabilityUnavailable;
use App\Runtime\RuntimeApplication;
use Illuminate\Support\ServiceProvider;

final class DefaultTarget
{
    public function __construct(public string|false|null $value = null) {}
    public function invoke(string|false|null $value = null): mixed { return $value; }
}
final class Helper {}
final class LocalTarget { public function __construct(public Helper $helper) {} }
final class NotifyTarget
{
    public function __construct(public array $drivers = [], public \Identity\Contracts\AccountReader|false|null $accounts = null) {}
}
final class TransferTarget
{
    public function __construct(public \Illuminate\Contracts\Container\Container|false|null $container = null) {}
}
final class UnknownAttributeTarget { public function __construct(#[\RuntimeAdmissionUnknown\ForeignAttribute] public string $value = 'default') {} }
#[\Illuminate\Container\Attributes\BindWhen(\stdClass::class, 'unknown')]
final class BindTarget {}
final class Factory
{
    public static int $effects = 0;
    public static function value(RuntimeApplication $app): string { ++self::$effects; return 'factory'; }
}
final class FixtureProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('test.inner', function () { ++Factory::$effects; return 'inner'; });
        $this->app->bind('test.outer', function ($app) { ++Factory::$effects; return $app->make('test.inner'); });
        $this->app->bind('test.throw', function () { ++Factory::$effects; throw new \RuntimeException('fixture exception'); });
        $this->app->bind('test.self', function ($app) { ++Factory::$effects; return $app->build($app->getBindings()['test.self']['concrete']); });
        $this->app->bind('test.cross', function ($app) { ++Factory::$effects; return $app->build($app->getBindings()['test.inner']['concrete']); });
        $this->app->singleton('test.shared', function () { ++Factory::$effects; return new \stdClass; });
        $this->app->registerContextual('di.context.notifications.value');
    }
}

function contextualCases(callable $fresh, callable $check, callable $denied): void
{
    $app = $fresh();
    foreach (['drivers', 'accounts', 'container'] as $name) {
        $before = Factory::$effects;
        $denied('original.raw_name.'.$name, fn () => $app->when($name === 'container' ? TransferTarget::class : NotifyTarget::class)->needs('$'.$name)->give(function () { ++Factory::$effects; }));
        $check(Factory::$effects === $before, 'original.zero_effects.'.$name);
    }
    $check($app->build(NotifyTarget::class)->drivers === [], 'original.unbound_default');
    $denied('original.typed_context', fn () => $app->when(NotifyTarget::class)->needs(\Identity\Contracts\AccountReader::class));
    foreach (['drivers', 'accounts'] as $name) {
        $denied('original.guarded_makeWith.'.$name, fn () => $app->when(NotifyTarget::class)->needs('$'.$name));
    }
    $check($app->makeWith(TransferTarget::class, ['container' => $app])->container === $app, 'original.named_real_container');
    $check((new TransferTarget(container: $app))->container === $app, 'original.direct_new_real_container');
    $check($app->build(DefaultTarget::class)->value === null, 'unbound.default');
    $check($app->make(LocalTarget::class)->helper instanceof Helper, 'unbound.local_helper');
    $check($app->call([new DefaultTarget, 'invoke'], ['value' => 'named']) === 'named', 'call.named');
    $check($app->call([new DefaultTarget, 'invoke']) === null, 'call.default');
    $autoload = [];
    $trap = static function (string $name) use (&$autoload): void {
        if (str_starts_with($name, 'RuntimeAdmissionUnknown\\')) { $autoload[] = $name; }
    };
    spl_autoload_register($trap, true, true);
    try {
        $denied('unknown_attribute.before_autoload', fn () => $app->build(UnknownAttributeTarget::class));
        $check($autoload === [], 'unknown_attribute.zero_autoload');
        $denied('BindWhen.before_constructor', fn () => $app->build(BindTarget::class));
    } finally { spl_autoload_unregister($trap); }
    $denied('raw.addContextual', fn () => $app->addContextualBinding(DefaultTarget::class, '$value', function () { ++Factory::$effects; }));
    $denied('raw.attribute_handler', fn () => $app->whenHasAttribute('Unknown', function () { ++Factory::$effects; }));
    $denied('raw.attribute_after', fn () => $app->afterResolvingAttribute('Unknown', function () { ++Factory::$effects; }));
    try {
        $app->registrationScope->run(new \stdClass, FixtureProvider::class, 'register', function () { ++Factory::$effects; });
        throw new \LogicException('Expected writer denial.');
    } catch (\LogicException $e) { $check(str_contains($e->getMessage(), 'writer'), 'scope.private_writer'); }
    foreach ([\Clubs\Application\Sessions\CreateAdHocSession::class => 'schools', \Government\Application\Ministry\GovernmentEvents::class => 'events'] as $target => $parameter) {
        $denied('owner.raw_name.'.$parameter, fn () => $app->when($target)->needs('$'.$parameter));
        $object = $app->make($target);
        $property = new \ReflectionProperty($target, $parameter);
        $check($property->getValue($object) === null, 'owner.default.'.$parameter);
        $value = static fn () => 'not invoked';
        $check($property->getValue($app->makeWith($target, [$parameter => $value])) === $value, 'owner.named_identity.'.$parameter);
    }
    $app->register(FixtureProvider::class);
    $before = Factory::$effects;
    $denied('admitted_context.unavailable', fn () => $app->make(DefaultTarget::class));
    $check(Factory::$effects === $before, 'admitted_context.zero_factory_effects');
    $check($app->makeWith(DefaultTarget::class, ['value' => 'supplied'])->value === 'supplied', 'admitted_context.named_override');
    $denied('admitted_context.duplicate_outside_scope', fn () => $app->registerContextual('di.context.notifications.value'));
    $denied('admitted_context.unknown_id', fn () => $app->registerContextual('di.context.notifications.unknown'));
    $denied('admitted_context.alias', fn () => $app->alias(DefaultTarget::class, 'context.alias'));
    $app->contextual['tamper']['$value'] = fn () => ++Factory::$effects;
    $denied('map.extra_other_target', fn () => $app->makeWith(TransferTarget::class, ['container' => $app]));
    $app = $fresh(true);
    $app->register(FixtureProvider::class);
    $before = Factory::$effects;
    $check($app->make(DefaultTarget::class)->value === 'factory' && $app->make(DefaultTarget::class)->value === 'factory', 'admitted_context.repeated_value');
    $check(Factory::$effects === $before + 2, 'admitted_context.invocation_no_cache');
}
