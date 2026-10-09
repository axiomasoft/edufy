<?php

declare(strict_types=1);

namespace AiCore\Application\Run;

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
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.application.run.aitaskevents.publish');
        \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new $class(
            tenant: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \AiCore\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: $payload,
            actor: $actor,
        ));
    }
}
