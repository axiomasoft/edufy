<?php

declare(strict_types=1);

namespace ContentStudio\Application\Content\Pipeline;

use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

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
        OwnerAdmission::require('content.application.content.pipeline.contentevents.publish');
        OwnerAdmission::resolve($this->events, EventBus::class)->publish(new $class(
            tenant: OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: OwnerAdmission::resolve($this->registry, EventRegistry::class),
            payload: $payload,
            actor: ['type' => $actorId === null ? 'system' : 'user', 'id' => $actorId],
        ));
    }
}
