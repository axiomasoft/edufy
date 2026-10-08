<?php
declare(strict_types=1);

// Independent real Laravel Container/BoundMethod experiment. These prototypes
// prove parameter behavior, never owner implementation or a foreign port.
$root = dirname(__DIR__, 5);
$map = require $root.'/vendor/composer/autoload_classmap.php';
$foreign = [];
spl_autoload_register(function (string $class) use ($root, $map, &$foreign): void {
    if (str_starts_with($class, 'SchoolOrg\\')) {
        $foreign[] = $class;
        throw new RuntimeException('foreign-autoload-trap:'.$class);
    }
    $path = $map[$class] ?? null;
    if (is_string($path) && str_starts_with($path, $root.'/vendor/')) {
        require_once $path;
    }
});
require $root.'/app/Runtime/CapabilityUnavailable.php';
final readonly class UnionDefaultRecheck
{
    public function __construct(public SchoolOrg\Contracts\ScheduleSource|Closure|null $calendar = null) {}
    public function pending(SchoolOrg\Contracts\ScheduleSource|Closure|null $calendar = null): never
    {
        throw new App\Runtime\CapabilityUnavailable('academy.sessions.calendar', 'school', 'C1_pending');
    }
}
final readonly class NullableDefaultRecheck
{
    public function __construct(public ?SchoolOrg\Contracts\ScheduleSource $calendar = null) {}
}
final readonly class NamedActualRecheck
{
    public function __construct(public Illuminate\Contracts\Container\Container|Closure|null $container = null) {}
    public function supplied(Illuminate\Contracts\Container\Container|Closure|null $container = null): mixed { return $container; }
}
$cases = [];
$bindings = 0;
$closureEffects = 0;
$lazy = function () use (&$closureEffects): never { $closureEffects++; throw new RuntimeException('closure-effect'); };
foreach ([false, true] as $bound) {
    $app = new Illuminate\Container\Container;
    if ($bound) {
        $app->bind(SchoolOrg\Contracts\ScheduleSource::class, function () use (&$bindings): never { $bindings++; throw new RuntimeException('bound-effect'); });
    }
    $app->bind('academy.union.prototype', UnionDefaultRecheck::class);
    $app->alias('academy.union.prototype', 'academy.union.alias');
    foreach (['make', 'build'] as $path) {
        $bindings = 0;
        $object = $app->$path(UnionDefaultRecheck::class);
        if ($object->calendar !== null || $bindings !== 0 || $foreign !== []) { throw new LogicException('union default resolved'); }
        $cases[] = ['bound'=>$bound, 'path'=>$path, 'union_default'=>null, 'bindings'=>$bindings, 'foreign'=>$foreign];
        $nullableOutcome = 'constructed';
        try { $app->$path(NullableDefaultRecheck::class); } catch (RuntimeException $e) { $nullableOutcome = $e->getMessage(); }
        if ($bindings !== ($bound ? 1 : 0) || $nullableOutcome !== ($bound ? 'bound-effect' : 'constructed') || $foreign !== []) { throw new LogicException('nullable comparison differed'); }
        $cases[] = ['bound'=>$bound, 'path'=>$path, 'nullable_outcome'=>$nullableOutcome, 'bindings'=>$bindings];
    }
    $bindings = 0;
    foreach (['academy.union.prototype','academy.union.alias'] as $abstract) {
        if ($app->make($abstract)->calendar !== null) { throw new LogicException('alias default differed'); }
        $cases[] = ['bound'=>$bound,'path'=>'make '.$abstract,'default_preserved'=>true];
    }
    $object = new UnionDefaultRecheck(calendar: $lazy);
    foreach ([[], ['calendar'=>$lazy]] as $parameters) {
        try { $app->call([$object,'pending'], $parameters); } catch (App\Runtime\CapabilityUnavailable $e) {
            if ($e->operation !== 'academy.sessions.calendar') { throw new LogicException('envelope differed'); }
            $cases[] = ['bound'=>$bound,'path'=>'BoundMethod call','supplied'=>count($parameters)>0,'operation'=>$e->operation];
        }
    }
    try { $object->pending(calendar:$lazy); } catch (App\Runtime\CapabilityUnavailable $e) {
        $cases[]=['bound'=>$bound,'path'=>'direct named closure','operation'=>$e->operation];
    }
    if ($bindings !== 0 || $closureEffects !== 0 || $foreign !== []) { throw new LogicException('pending caused dependency effects'); }
}
$app = new Illuminate\Container\Container;
$injected = new Illuminate\Container\Container;
// build has no parameter-array API; named supplied objects use new/make/makeWith.
foreach (['new','make','makeWith'] as $path) {
    $object = $path === 'new' ? new NamedActualRecheck(container:$injected) : $app->$path(NamedActualRecheck::class,['container'=>$injected]);
    if ($object->container !== $injected || $app->call([$object,'supplied'],['container'=>$injected]) !== $injected || $object->supplied(container:$injected) !== $injected) { throw new LogicException('actual named injection changed'); }
    $cases[]=['path'=>$path.' named actual Container + BoundMethod/direct','identity_preserved'=>true];
}
echo json_encode(['scope'=>'independent_parameter_shape_only','php'=>PHP_VERSION,'cases'=>$cases,'foreign_autoload_attempts'=>$foreign,'foreign_objects'=>0,'closure_effects'=>$closureEffects,'DB'=>0,'provider_boot'=>false],JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n";
