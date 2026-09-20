<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use Platform\Contracts\DomainEvent;
use Platform\Contracts\EventBus;
use Platform\Contracts\EventRegistry;
use Platform\Contracts\TenantContext;

final readonly class ContentEvents
{
    public function __construct(
        private EventBus $events,
        private EventRegistry $registry,
        private TenantContext $tenant,
    ) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, ?string $actorId): void
    {
        $this->events->publish(new $class(
            tenant: $this->tenant,
            registry: $this->registry,
            payload: $payload,
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId],
        ));
    }
}
