<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use Platform\Contracts\DomainEvent;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class AiTaskEvents
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     * @param  array{type: string, id: ?string}  $actor
     */
    public function publish(string $class, array $payload, array $actor = ['type' => 'system', 'id' => null]): void
    {
        $this->events->publish(new $class(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: $payload,
            actor: $actor,
        ));
    }
}
