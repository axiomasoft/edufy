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
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, ?string $actorId): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.application.content.pipeline.contentevents.publish');
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Platform\Contracts\EventBus::class)->publish(new $class(
            tenant: \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \ContentStudio\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Platform\Contracts\EventRegistry::class),
            payload: $payload,
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId],
        ));
    }
}
