<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class AiTaskEvents
{
    public function __construct(
        private EventBus|false|null $events = null,
        private EventRegistry|false|null $registry = null,
        private TenantContext|false|null $tenant = null,
    ) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     * @param  array{type: string, id: ?string}  $actor
     */
    public function publish(string $class, array $payload, array $actor = ['type' => 'system', 'id' => null]): void
    {
        OwnerAdmission::require('ai.application.run.aitaskevents.publish');
        OwnerAdmission::resolve($this->events, EventBus::class)->publish(new $class(
            tenant: OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: OwnerAdmission::resolve($this->registry, EventRegistry::class),
            payload: $payload,
            actor: $actor,
        ));
    }
}
