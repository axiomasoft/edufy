<?php
declare(strict_types=1);

// Actual Container + actual CalendarFilter, no Composer bootstrap or fake contracts.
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
require $root.'/Modules/Clubs/src/Application/Materialization/CalendarFilter.php';
require $root.'/app/Runtime/CapabilityUnavailable.php';
$out = ['php' => PHP_VERSION, 'provider_boot' => false, 'foreign_objects' => 0,
        'DB' => 0, 'callbacks_executed' => 0, 'cases' => []];
foreach (['make', 'build'] as $method) {
    $app = new Illuminate\Container\Container;
    $admissions = 0;
    $app->beforeResolving(function (string $abstract) use (&$admissions): void {
        if ($abstract === Clubs\Application\Materialization\CalendarFilter::class) {
            $admissions++;
            throw new App\Runtime\CapabilityUnavailable('academy.sessions.calendar', 'school', 'C1_pending');
        }
    });
    $autoload = [];
    try {
        $app->$method(Clubs\Application\Materialization\CalendarFilter::class);
        throw new LogicException('unexpected success');
    } catch (Throwable $error) {
        $out['cases'][$method] = ['exception' => $error::class, 'message' => $error->getMessage(),
            'admissions' => $admissions,
            'foreign_autoload_attempts' => array_values(array_filter($autoload, fn ($c) => str_starts_with($c, 'SchoolOrg\\')))];
    }
}
if ($out['cases']['make']['admissions'] !== 1 || $out['cases']['make']['foreign_autoload_attempts'] !== []
    || $out['cases']['build']['admissions'] !== 0
    || $out['cases']['build']['foreign_autoload_attempts'] !== ['SchoolOrg\\Contracts\\ScheduleSource']) {
    throw new LogicException('reproduction differed');
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
