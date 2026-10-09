<?php

declare(strict_types=1);

/*
 * Container sweep (review F2d): boots apps/<service> exactly as its Boot test does and resolves every instantiable
 * class of the service's modules (src/{Application,Infrastructure,Presentation}) through the container.
 *   ok           resolved
 *   unavailable  threw CapabilityUnavailable (a named fail-closed adapter; allowed)
 *   binding      BindingResolutionException because an interface/abstract class has no binding, or a class does not
 *                exist  -> FAIL (the raw error a use case would throw in production instead of CapabilityUnavailable)
 *   blocked      same as `binding`, but listed in container-sweep.known.json (owner decision pending); shrink-only:
 *                a listed class that now resolves, or that fails for another reason, is a FAIL
 *   skipped      not instantiable here (abstract/interface/trait/enum/exception) or has a required scalar/array
 *                constructor argument the container cannot know
 *   other        any other Throwable (e.g. a constructor needing a database); counted and reported, never hidden
 * A service without real modules (admin BFF, skeleton-only learning) sweeps the chassis packages instead; an empty
 * discovery is a FAIL.
 *
 * Usage: php tools/tests/container-sweep.php <service> [--out=<file>] [--known=<file>]
 * Needs apps/<service>/vendor (composer install). Exit 0 clean, 1 FAIL, 2 cannot run, 64 usage.
 */

use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Application;

$root = dirname(__DIR__, 2);
$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a): bool => ! str_starts_with($a, '--')));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z]+)=(.*)$/', $a, $m) === 1) {
        $opts[$m[1]] = $m[2];
    }
}
if (count($args) !== 1 || preg_match('/^[a-z][a-z0-9-]*$/', $args[0]) !== 1) {
    fwrite(STDERR, "Usage: php tools/tests/container-sweep.php <service> [--out=<file>] [--known=<file>]\n");
    exit(64);
}
$service = $args[0];
$app = $root.'/apps/'.$service;
$manifest = is_file($app.'/service.json') ? json_decode((string) file_get_contents($app.'/service.json'), true) : null;
if (! is_array($manifest) || ! is_file($app.'/vendor/autoload.php')) {
    fwrite(STDERR, "container-sweep: apps/{$service}/service.json or vendor missing (composer -d apps/{$service} install)\n");
    exit(2);
}
$cwd = (string) getcwd();
foreach (['out', 'known'] as $key) {
    if (isset($opts[$key]) && ! str_starts_with($opts[$key], '/')) {
        $opts[$key] = $cwd.'/'.$opts[$key];
    }
}
$knownFile = $opts['known'] ?? __DIR__.'/container-sweep.known.json';
$known = is_file($knownFile) ? (json_decode((string) file_get_contents($knownFile), true)['classes'][$service] ?? []) : [];

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';
chdir($app);
require $app.'/vendor/autoload.php';

/** @var Application $laravel */
$laravel = require $app.'/bootstrap/app.php';
$laravel->make(Kernel::class)->bootstrap();

// source roots: [namespace prefix, dir] of every module of the service (its composer.json psr-4, as installed in the app vendor), else the chassis
$roots = [];
$chassis = array_diff($manifest['modules'], $manifest['skeleton_modules'] ?? []) === [];
$scopes = $chassis ? ['packages/runtime', 'packages/kernel'] : array_map(
    static function (string $module) use ($root, $service): string {
        $dirs = glob($root.'/modules/'.$service.'/'.$module, GLOB_ONLYDIR) ?: [];

        return $dirs[0] ?? $root.'/modules/'.$service.'/'.$module;
    },
    $manifest['modules'],
);
foreach ($scopes as $scope) {
    $dir = str_starts_with($scope, '/') ? $scope : $root.'/'.$scope;
    $composer = json_decode((string) @file_get_contents($dir.'/composer.json'), true);
    // the classes the app really loads: its vendor copy of the package, not the source directory
    $installed = $app.'/vendor/'.($composer['name'] ?? '-');
    foreach ($composer['autoload']['psr-4'] ?? [] as $prefix => $path) {
        $roots[] = [$prefix, $installed.'/'.trim((string) $path, '/')];
    }
}
$layers = $chassis ? [''] : ['Application', 'Infrastructure', 'Presentation'];

$counts = ['classes' => 0, 'ok' => 0, 'unavailable' => 0, 'binding' => 0, 'blocked' => 0, 'skipped' => 0, 'other' => 0, 'unloadable' => 0];
$failures = [];
$seenKnown = [];
foreach ($roots as [$prefix, $dir]) {
    if (! is_dir($dir)) {
        continue;
    }
    foreach ($layers as $layer) {
        $base = $layer === '' ? $dir : $dir.'/'.$layer;
        if (! is_dir($base)) {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $class = $prefix.str_replace('/', '\\', substr($file->getPathname(), strlen($dir) + 1, -4));
            $counts['classes']++;
            if (! class_exists($class)) {
                $counts[interface_exists($class) || trait_exists($class) || enum_exists($class) ? 'skipped' : 'unloadable']++;

                continue;
            }
            $reflection = new ReflectionClass($class);
            if (! $reflection->isInstantiable() || $reflection->isSubclassOf(Throwable::class)) {
                $counts['skipped']++;

                continue;
            }
            $scalar = false;
            foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                if (! $parameter->isOptional() && ! $parameter->allowsNull() && ($type === null || ($type instanceof ReflectionNamedType && $type->isBuiltin()) || $type instanceof ReflectionUnionType)) {
                    $scalar = true;
                }
            }
            if ($scalar) {
                $counts['skipped']++;

                continue;
            }
            try {
                $laravel->make($class);
                $counts['ok']++;
                if (isset($known[$class])) {
                    $failures[] = "{$class}: listed as blocked but now resolves; remove it from container-sweep.known.json";
                }
            } catch (CapabilityUnavailable) {
                $counts['unavailable']++;
            } catch (BindingResolutionException $e) {
                $target = preg_match('/Target \[([^\]]+)\] is not instantiable/', $e->getMessage(), $m) === 1 ? $m[1] : null;
                $missingClass = preg_match('/Target class \[([^\]]+)\] does not exist/', $e->getMessage(), $m2) === 1 ? $m2[1] : null;
                $abstract = $target !== null && (interface_exists($target) || (class_exists($target) && (new ReflectionClass($target))->isAbstract()));
                if ($target !== null && ! $abstract) {
                    $counts['skipped']++; // a value type (enum, concrete class with scalar argument) the container cannot build

                    continue;
                }
                if ($target === null && $missingClass === null && str_contains($e->getMessage(), 'Unresolvable dependency resolving [Parameter')) {
                    $counts['skipped']++; // a constructor value (string/array) only the owner's wiring can supply

                    continue;
                }
                $why = $target !== null ? "no binding for {$target}" : ($missingClass !== null ? "class {$missingClass} does not exist" : $e->getMessage());
                if (($known[$class] ?? null) === $target && $target !== null) {
                    $counts['blocked']++;
                    $seenKnown[$class] = true;
                } else {
                    $counts['binding']++;
                    $failures[] = "{$class}: {$why}";
                }
            } catch (Throwable $e) {
                $counts['other']++;
                if (isset($known[$class])) {
                    $failures[] = "{$class}: listed as blocked but fails with ".$e::class;
                }
            }
        }
    }
}
foreach ($known as $class => $target) {
    if (! isset($seenKnown[$class]) && ! array_filter($failures, static fn (string $f): bool => str_starts_with($f, $class.':'))) {
        $failures[] = "{$class}: listed as blocked but was not found by the sweep; remove it from container-sweep.known.json";
    }
}
if ($counts['ok'] + $counts['unavailable'] + $counts['binding'] + $counts['blocked'] === 0) {
    $failures[] = 'no instantiable class was resolved (empty discovery is not a pass)';
}
$result = ['service' => $service, 'counts' => $counts, 'failures' => array_slice($failures, 0, 200)];
if (isset($opts['out'])) {
    @mkdir(dirname($opts['out']), 0777, true);
    file_put_contents($opts['out'], json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
}
$line = sprintf('container-sweep %s: classes=%d ok=%d unavailable=%d binding=%d blocked=%d skipped=%d other=%d unloadable=%d',
    $service, ...array_values($counts));
if ($failures !== []) {
    fwrite(STDERR, $line.' FAIL'."\n  ".implode("\n  ", array_slice($failures, 0, 60))."\n");
    exit(1);
}
fwrite(STDOUT, $line.' OK'."\n");
