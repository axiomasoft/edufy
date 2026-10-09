<?php

declare(strict_types=1);

namespace Social\Application;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class SocialEvents
{
    public function __construct(private EventBus|false|null $events = null, private EventRegistry|false|null $registry = null, private TenantContext|false|null $tenant = null) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, string $actorId): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.application.socialevents.publish');
        \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new $class(
            tenant: \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Social\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: $payload,
            actor: ['type' => 'user', 'id' => $actorId],
        ));
    }
}
