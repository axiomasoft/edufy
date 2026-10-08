<?php

declare(strict_types=1);

namespace App\Runtime;

use Closure;
use ReflectionFunction;

final class CompositionTrace
{
    private array $entries = [];

    public function record(string $kind, array $value): void { $this->entries[$kind][] = $value; }

    public static function target(mixed $value): mixed
    {
        if ($value instanceof Closure) {
            $reflection = new ReflectionFunction($value);

            return ['factory' => true, 'source' => $reflection->getFileName(), 'line' => $reflection->getStartLine()];
        }

        return is_object($value) ? $value::class : $value;
    }

    public function snapshot(RuntimeApplication $app): array
    {
        $bindings = [];
        foreach ($app->getBindings() as $abstract => $binding) {
            $bindings[$abstract] = ['concrete' => self::target($binding['concrete']), 'shared' => $binding['shared']];
        }
        ksort($bindings);
        $routes = [];
        foreach ($app['router']->getRoutes() as $route) {
            $routes[] = ['name' => $route->getName(), 'uri' => $route->uri(), 'methods' => $route->methods(),
                'action' => $route->getActionName(), 'middleware' => $route->middleware(),
                'record' => $route->getAction('runtime_record')['id'] ?? null];
        }
        $handlers = [];
        foreach ($app['events']->getRawListeners() as $event => $listeners) {
            $handlers[$event] = array_map(self::target(...), $listeners);
        }
        ksort($handlers);
        $schedules = [];
        if ($app->resolved(\Illuminate\Console\Scheduling\Schedule::class)) {
            foreach ($app->make(\Illuminate\Console\Scheduling\Schedule::class)->events() as $event) {
                $schedules[] = ['command' => $event->command ?? null, 'expression' => $event->expression, 'timezone' => $event->timezone];
            }
        }
        $registries = [];
        foreach ([
            'fsm' => 'Platform\\Infrastructure\\StateMachine\\StateMachineRegistry',
            'lifecycle' => 'Edufy\\Kernel\\Lifecycle\\LocalLifecycleRegistry',
            'settings' => 'Edufy\\Kernel\\Settings\\LocalSettingsScopeRegistry',
            'attachments' => 'Edufy\\Kernel\\Attachments\\LocalAttachmentRegistry',
            'retention_readers' => 'Edufy\\Kernel\\Lifecycle\\LocalRetentionReaderRegistry',
        ] as $kind => $class) {
            if ($app->resolved($class)) {
                $registries[$kind] = $app->make($class)->snapshot();
            }
        }

        return [
            'registration_attempts' => $this->entries,
            'loaded_providers' => array_keys(array_filter($app->getLoadedProviders())),
            'deferred_providers' => $app->getDeferredServices(), 'bindings' => $bindings,
            'routes' => $routes, 'middleware' => $app['router']->getMiddleware(),
            'middleware_groups' => $app['router']->getMiddlewareGroups(), 'handlers' => $handlers,
            'policies' => $app->bound(\Illuminate\Contracts\Auth\Access\Gate::class) ? $app->make(\Illuminate\Contracts\Auth\Access\Gate::class)->policies() : [],
            'morph_map' => \Illuminate\Database\Eloquent\Relations\Relation::morphMap(),
            'schedules' => $schedules, 'registries' => $registries,
            'migration_paths' => $app->resolved('migrator') ? $app->make('migrator')->paths() : [],
            'migration_registry_resolved' => $app->resolved('migrator'),
            'loaded_classes' => get_declared_classes(), 'included_files' => get_included_files(),
        ];
    }
}
