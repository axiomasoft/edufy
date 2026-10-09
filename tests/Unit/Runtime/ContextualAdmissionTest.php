<?php

declare(strict_types=1);

namespace RuntimeAdmissionTests;

use App\Runtime\RuntimeApplication;
use Clubs\Application\Sessions\CreateAdHocSession;
use Edufy\Kernel\Lifecycle\PersonalData;
use Government\Application\Ministry\GovernmentEvents;
use Identity\Contracts\AccountReader;
use Illuminate\Container\Attributes\BindWhen;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Bootstrap\SetRequestForConsole;
use Illuminate\Support\ServiceProvider;
use Platform\Contracts\PersonalDataExtra;
use RuntimeAdmissionUnknown\ForeignAttribute;

final class DefaultTarget
{
    public function __construct(public string|false|null $value = null) {}

    public function invoke(string|false|null $value = null): mixed
    {
        return $value;
    }
}
final class Helper {}
final class LocalTarget
{
    public function __construct(public Helper $helper) {}
}
final class NotifyTarget
{
    public function __construct(public array $drivers = [], public AccountReader|false|null $accounts = null) {}
}
final class TransferTarget
{
    public function __construct(public Container|false|null $container = null) {}
}
final class UnknownAttributeTarget
{
    public function __construct(#[ForeignAttribute] public string $value = 'default') {}
}
#[BindWhen(\stdClass::class, 'unknown')]
final class BindTarget {}
#[Table('runtime_fixture')]
#[PersonalData(subject: 'subject_id')]
final class MetadataTarget
{
    public function __construct(public string $value = 'default') {}
}
#[PersonalDataExtra(subject: 'subject_id')]
final class MetadataLookalikeTarget {}
final class WrongMetadataScopeTarget
{
    public function __construct(#[PersonalData(subject: 'subject_id')] public string $value = 'default') {}
}
final class FixtureConfiguration extends LoadConfiguration
{
    protected function loadConfigurationFiles(Application $app, Repository $repository)
    {
        throw new \RuntimeException('fixture stops after real config instances');
    }
}
final class FixtureValues
{
    public static function config(RuntimeApplication $app): void
    {
        try {
            (new FixtureConfiguration)->bootstrap($app);
        } catch (\RuntimeException $error) {
            if ($error->getMessage() !== 'fixture stops after real config instances') {
                throw $error;
            }
        }
    }

    public static function request(RuntimeApplication $app): void
    {
        (new SetRequestForConsole)->bootstrap($app);
    }

    public static function ordinary(RuntimeApplication $app, string $key, mixed $value): void
    {
        $app->instance($key, $value);
    }
}
final class Factory
{
    public static int $effects = 0;

    public static bool $corruptCache = false;

    public static function value(RuntimeApplication $app): string
    {
        self::$effects++;

        return 'factory';
    }
}
final class FixtureProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind('test.inner', function () {
            Factory::$effects++;

            return 'inner';
        });
        $this->app->bind('test.outer', function ($app) {
            Factory::$effects++;

            return $app->make('test.inner');
        });
        $this->app->bind('test.throw', function () {
            Factory::$effects++;
            throw new \RuntimeException('fixture exception');
        });
        $this->app->bind('test.self', function ($app) {
            Factory::$effects++;

            return $app->build($app->getBindings()['test.self']['concrete']);
        });
        $this->app->bind('test.cross', function ($app) {
            Factory::$effects++;

            return $app->build($app->getBindings()['test.inner']['concrete']);
        });
        $this->app->singleton('test.shared', function ($app) {
            Factory::$effects++;
            if (Factory::$corruptCache) {
                (new \ReflectionProperty($app, 'instances'))->setValue($app, ['test.shared' => new \stdClass]);
            }

            return new \stdClass;
        });
        $this->app->registerContextual('di.context.notifications.value');
    }
}

function contextualCases(callable $fresh, callable $check, callable $denied): void
{
    $app = $fresh();
    foreach (['drivers', 'accounts', 'container'] as $name) {
        $before = Factory::$effects;
        $denied('original.raw_name.'.$name, fn () => $app->when($name === 'container' ? TransferTarget::class : NotifyTarget::class)->needs('$'.$name)->give(function () {
            Factory::$effects++;
        }));
        $check(Factory::$effects === $before, 'original.zero_effects.'.$name);
    }
    $check($app->build(NotifyTarget::class)->drivers === [], 'original.unbound_default');
    $denied('original.typed_context', fn () => $app->when(NotifyTarget::class)->needs(AccountReader::class));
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
        if (str_starts_with($name, 'RuntimeAdmissionUnknown\\') || $name === 'Platform\\Contracts\\PersonalDataExtra') {
            $autoload[] = $name;
        }
    };
    spl_autoload_register($trap, true, true);
    try {
        $denied('unknown_attribute.before_autoload', fn () => $app->build(UnknownAttributeTarget::class));
        $denied('metadata.lookalike_before_autoload', fn () => $app->build(MetadataLookalikeTarget::class));
        $check($autoload === [], 'unknown_attribute.zero_autoload');
        $denied('BindWhen.before_constructor', fn () => $app->build(BindTarget::class));
    } finally {
        spl_autoload_unregister($trap);
    }
    $denied('raw.addContextual', fn () => $app->addContextualBinding(DefaultTarget::class, '$value', function () {
        Factory::$effects++;
    }));
    $denied('raw.attribute_handler', fn () => $app->whenHasAttribute('Unknown', function () {
        Factory::$effects++;
    }));
    $denied('raw.attribute_after', fn () => $app->afterResolvingAttribute('Unknown', function () {
        Factory::$effects++;
    }));
    try {
        $app->registrationScope->run(new \stdClass, FixtureProvider::class, 'register', function () {
            Factory::$effects++;
        });
        throw new \LogicException('Expected writer denial.');
    } catch (\LogicException $e) {
        $check(str_contains($e->getMessage(), 'writer'), 'scope.private_writer');
    }
    foreach ([CreateAdHocSession::class => 'schools', GovernmentEvents::class => 'events'] as $target => $parameter) {
        $denied('owner.raw_name.'.$parameter, fn () => $app->when($target)->needs('$'.$parameter));
        $object = $app->make($target);
        $property = new \ReflectionProperty($target, $parameter);
        $check($property->getValue($object) === null, 'owner.default.'.$parameter);
        $value = static fn () => 'not invoked';
        $check($property->getValue($app->makeWith($target, [$parameter => $value])) === $value, 'owner.named_identity.'.$parameter);
    }
    $check($app->make(MetadataTarget::class)->value === 'default', 'metadata.two_exact_class_declarations');
    $check($app->makeWith(MetadataTarget::class, ['value' => 'named'])->value === 'named', 'metadata.named_default_compatibility');
    $denied('metadata.wrong_scope', fn () => $app->build(WrongMetadataScopeTarget::class));
    $app->register(FixtureProvider::class);
    $before = Factory::$effects;
    $denied('admitted_context.instance_proven_source', fn () => FixtureValues::ordinary($app, DefaultTarget::class, new Helper));
    $denied('admitted_context.instance_unproven_source', fn () => $app->instance(DefaultTarget::class, new Helper));
    $check(! $app->isShared(DefaultTarget::class), 'admitted_context.instance_denial_pre_mutation');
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
