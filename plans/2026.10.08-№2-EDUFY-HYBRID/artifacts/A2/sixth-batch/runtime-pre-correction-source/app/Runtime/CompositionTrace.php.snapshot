<?php

declare(strict_types=1);

namespace App\Runtime;

use Closure;
use ReflectionFunction;

final class CompositionTrace
{
    private array $entries = [];
    private int $diSequence = 0;

    private ?\WeakMap $sqlRegistrations = null;

    /** Kernel obtains the publisher when it creates the concrete registry. */
    public function sqlPublisher(\Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry $registry,
        RuntimeApplication $app, RuntimeSelection $selection, Closure $revalidate): Closure
    {
        if ($app->selection !== $selection || $app->compositionTrace !== $this) {
            throw new \LogicException('SQL trace application identity mismatch.');
        }
        $this->sqlRegistrations ??= new \WeakMap;
        if (isset($this->sqlRegistrations[$registry])) {
            throw new \LogicException('SQL registry already has a publisher.');
        }
        $this->sqlRegistrations[$registry] = ['app' => $app, 'selection' => $selection, 'revalidate' => $revalidate, 'entries' => []];

        return function ($registered, array $descriptor) use ($registry, $app, $selection): void {
            $state = $this->sqlRegistrations[$registry];
            $class = $descriptor['class'] ?? null;
            if ($registered !== $registry || $state['app'] !== $app || $state['selection'] !== $selection
                || ! is_string($class) || isset($state['entries'][$class])
                || $app->registrationScope->current() !== ($descriptor['provider'] ?? null)) {
                throw new \LogicException('SQL publication authority mismatch.');
            }
            ($state['revalidate'])($descriptor);
            $state['entries'][$class] = $descriptor;
            // This single assignment is the commit. Nothing fallible follows it.
            $this->sqlRegistrations[$registry] = $state;
        };
    }

    private function sqlSnapshot(RuntimeApplication $app): array
    {
        $class = \Platform\Infrastructure\Tenancy\TenantSqlOwnerExemptionRegistry::class;
        if (! $app->resolved($class)) {
            return [null, ['resolved' => false, 'entries' => []]];
        }
        $registry = $app->make($class);
        $classes = $registry->snapshot();
        $state = $this->sqlRegistrations[$registry] ?? null;
        if ($state === null || $state['app'] !== $app || $state['selection'] !== $app->selection) {
            if ($classes === []) {
                return [[], ['resolved' => true, 'entries' => []]];
            }
            throw new \LogicException('SQL registration lacks committed evidence.');
        }
        $committed = array_keys($state['entries']);
        sort($committed);
        if ($classes !== $committed) {
            throw new \LogicException('SQL snapshot differs from committed evidence.');
        }
        $entries = [];
        foreach ($classes as $exemption) {
            $descriptor = $state['entries'][$exemption];
            ($state['revalidate'])($descriptor);
            $entries[] = array_intersect_key($descriptor, array_flip(['class', 'owner', 'provider', 'process', 'path',
                'sha256', 'source_scope', 'registration_source', 'record', 'disposition', 'capability']));
        }

        return [$classes, ['resolved' => true, 'entries' => $entries]];
    }

    public function record(string $kind, array $value): void
    {
        if ($kind === 'di_context') { $value['sequence'] = ++$this->diSequence; }
        $this->entries[$kind][] = $value;
    }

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
        $app->assertDIIntegrity();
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

        [$registries['tenant_sql_owner_exemptions'], $sqlEvidence] = $this->sqlSnapshot($app);

        return [
            'registration_attempts' => $this->entries,
            'loaded_providers' => array_keys(array_filter($app->getLoadedProviders())),
            'deferred_providers' => $app->getDeferredServices(), 'bindings' => $bindings,
            'routes' => $routes, 'middleware' => $app['router']->getMiddleware(),
            'middleware_groups' => $app['router']->getMiddlewareGroups(), 'handlers' => $handlers,
            'policies' => $app->bound(\Illuminate\Contracts\Auth\Access\Gate::class) ? $app->make(\Illuminate\Contracts\Auth\Access\Gate::class)->policies() : [],
            'morph_map' => \Illuminate\Database\Eloquent\Relations\Relation::morphMap(),
            'schedules' => $schedules, 'registries' => $registries,
            'registry_evidence' => ['tenant_sql_owner_exemptions' => $sqlEvidence],
            'migration_paths' => $app->resolved('migrator') ? $app->make('migrator')->paths() : [],
            'migration_registry_resolved' => $app->resolved('migrator'),
            'loaded_classes' => get_declared_classes(), 'included_files' => get_included_files(),
        ];
    }
}
