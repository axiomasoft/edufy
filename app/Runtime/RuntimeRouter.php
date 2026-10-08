<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Routing\Router;

final class RuntimeRouter extends Router
{
    public function __construct(Dispatcher $events, private readonly RuntimeApplication $runtime)
    {
        parent::__construct($events, $runtime);
    }

    public function addRoute($methods, $uri, $action)
    {
        $route = $this->createRoute($methods, $uri, $action);
        $target = $route->getActionName();
        $provider = $this->runtime->registrationScope->current();
        $matches = array_filter($this->runtime->composition->records('route', false), function (array $record) use ($target, $route, $provider): bool {
            return ($record['action'] ?? $record['target']) === $target
                && ($record['provider'] ?? null) === $provider
                && ($record['uri'] ?? null) === $route->uri()
                && ($record['methods'] ?? null) === $route->methods();
        });
        if (count($matches) !== 1) {
            throw new \RuntimeException('Unlisted or ambiguous runtime route: '.$route->uri().' '.$target);
        }
        $record = array_values($matches)[0];
        $active = $this->runtime->composition->enabled($record);
        $this->runtime->compositionTrace->record('routes', ['id' => $record['id'], 'provider' => $provider, 'uri' => $route->uri(), 'action' => $target, 'active' => $active]);
        if (! $active) {
            return $route;
        }
        if ($record['disposition'] === 'pending_capability') {
            $route->setAction(array_merge($route->getAction(), ['uses' => UnavailableAction::class.'@__invoke', 'controller' => UnavailableAction::class.'@__invoke', 'runtime_record' => $record]));
        } else {
            $route->setAction(array_merge($route->getAction(), ['runtime_record' => $record]));
        }

        return $this->routes->add($route);
    }

    public function aliasMiddleware($name, $class)
    {
        $record = $this->runtime->composition->recordFor('middleware', $name);
        $provider = $this->runtime->registrationScope->current();
        if ($record === null || ($record['class'] ?? null) !== $class || ($record['provider'] ?? null) !== $provider) {
            throw new \RuntimeException('Unlisted middleware alias: '.$name);
        }
        $active = $this->runtime->composition->enabled($record);
        $this->runtime->compositionTrace->record('middleware', ['id' => $record['id'], 'provider' => $provider, 'alias' => $name, 'class' => $class, 'active' => $active]);

        return $active ? parent::aliasMiddleware($name, $class) : $this;
    }

    public function setCompiledRoutes(array $routes)
    {
        foreach ($routes['attributes'] ?? [] as $attributes) {
            $record = $attributes['action']['runtime_record'] ?? null;
            $expected = $this->runtime->composition->records('route')[$record['id'] ?? ''] ?? null;
            if (! is_array($record) || $expected !== $record
                || ($attributes['uri'] ?? null) !== ($record['uri'] ?? null)
                || ($attributes['methods'] ?? null) !== ($record['methods'] ?? null)
                || ($attributes['action']['uses'] ?? null) !== ($record['disposition'] === 'pending_capability' ? UnavailableAction::class.'@__invoke' : ($record['action'] ?? $record['target']))) {
                throw new \RuntimeException('Cached route is outside the active composition.');
            }
        }
        parent::setCompiledRoutes($routes);
    }
}
