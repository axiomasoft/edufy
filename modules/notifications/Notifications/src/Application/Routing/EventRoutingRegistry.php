<?php

declare(strict_types=1);

namespace Notifications\Application\Routing;

use LogicException;

final readonly class EventRoutingRegistry
{
    /** @param array<string, array{category: string, audience: string, entity_field?: string, visibility?: string}> $routes */
    public function __construct(private array $routes) {}

    /** @return array{category: string, audience: string, entity_field?: string, visibility?: string} */
    public function routeFor(string $eventName): array
    {
        return $this->routes[$eventName] ?? throw new LogicException("Неизвестный маршрут уведомления {$eventName}.");
    }
}
