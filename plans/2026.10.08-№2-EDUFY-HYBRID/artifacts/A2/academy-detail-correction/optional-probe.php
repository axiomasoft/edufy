<?php
declare(strict_types=1);

// Parameter-shape experiment, not a production owner acceptance test.
// Actual Laravel Container/BoundMethod; real contract name, no contract definition.
$root = dirname(__DIR__, 5);
$map = require $root.'/vendor/composer/autoload_classmap.php';
$autoload = [];
spl_autoload_register(function (string $class) use ($root, $map, &$autoload): void {
    $autoload[] = $class;
    if (str_starts_with($class, 'SchoolOrg\\')) {
        throw new RuntimeException('foreign-autoload-trap:'.$class);
    }
    $path = $map[$class] ?? null;
    if (is_string($path) && str_starts_with($path, $root.'/vendor/')) {
        require_once $path;
    }
});
require $root.'/app/Runtime/CapabilityUnavailable.php';
final class NullableParameterPrototype
{
    public function __construct(public ?SchoolOrg\Contracts\ScheduleSource $calendar = null) {}
}
final class LazyParameterPrototype
{
    public function __construct(public SchoolOrg\Contracts\ScheduleSource|Closure|null $calendar = null) {}
    public function local(): bool { return false; }
    public function pending(SchoolOrg\Contracts\ScheduleSource|Closure|null $calendar = null): void
    {
        throw new App\Runtime\CapabilityUnavailable('academy.sessions.calendar', 'school', 'C1_pending');
    }
}
$out = ['php' => PHP_VERSION, 'scope' => 'parameter_shape_only', 'provider_boot' => false, 'cases' => []];
foreach ([false, true] as $bound) {
    $app = new Illuminate\Container\Container;
    $bindingAttempts = 0;
    if ($bound) {
        $app->bind(SchoolOrg\Contracts\ScheduleSource::class, function () use (&$bindingAttempts): never {
            $bindingAttempts++;
            throw new RuntimeException('bound-foreign-resolution-trap');
        });
    }
    foreach ([NullableParameterPrototype::class, LazyParameterPrototype::class] as $prototype) {
        foreach (['make', 'build'] as $method) {
            $autoload = [];
            $bindingAttempts = 0;
            try {
                $object = $app->$method($prototype);
                $outcome = 'constructed';
            } catch (Throwable $error) {
                $outcome = $error->getMessage();
            }
            $foreign = array_values(array_filter($autoload, fn ($c) => str_starts_with($c, 'SchoolOrg\\')));
            $expectedAttempts = $bound && $prototype === NullableParameterPrototype::class ? 1 : 0;
            if ($bindingAttempts !== $expectedAttempts || $foreign !== []
                || ($prototype === LazyParameterPrototype::class && $outcome !== 'constructed')) {
                throw new LogicException('Parameter premise differed');
            }
            $out['cases'][] = compact('prototype', 'method', 'bound', 'outcome', 'bindingAttempts', 'foreign');
        }
    }
    $autoload = [];
    $bindingAttempts = 0;
    $lazy = new LazyParameterPrototype;
    if ($lazy->local() !== false) { throw new LogicException('local branch differed'); }
    try { $app->call([$lazy, 'pending']); } catch (App\Runtime\CapabilityUnavailable $error) {
        $out['cases'][] = ['method' => 'Container::call union default', 'bound' => $bound, 'outcome' => $error->operation];
    }
    if ($bindingAttempts !== 0 || array_filter($autoload, fn ($c) => str_starts_with($c, 'SchoolOrg\\')) !== []) {
        throw new LogicException('BoundMethod resolved union collaborator');
    }
}
$closureCalls = 0;
$lazy = new LazyParameterPrototype(calendar: function () use (&$closureCalls): never {
    $closureCalls++;
    throw new RuntimeException('lazy-collaborator-effect-trap');
});
try { $lazy->pending(calendar: $lazy->calendar); } catch (App\Runtime\CapabilityUnavailable $error) {
    $out['cases'][] = ['method' => 'new named closure + direct supplied method', 'outcome' => $error->operation];
}
if ($closureCalls !== 0) { throw new LogicException('named lazy collaborator invoked before admission'); }
$realContainer = new Illuminate\Container\Container;
// Actual already-admitted collaborator supplied by name, no invented contract.
$withReal = new class(container: $realContainer) {
    public function __construct(public Illuminate\Container\Container|Closure|null $container = null) {}
};
if ($withReal->container !== $realContainer) { throw new LogicException('named actual injection changed'); }
$out['cases'][] = ['method' => 'new named actual Container injection', 'identity_preserved' => true];
$out['foreign_objects'] = 0;
$out['DB'] = 0;
$out['closure_calls'] = $closureCalls;
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
