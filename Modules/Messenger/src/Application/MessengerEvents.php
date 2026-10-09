<?php

declare(strict_types=1);

namespace Messenger\Application;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class MessengerEvents
{
    public function __construct(private EventBus|false|null $events = null, private EventRegistry|false|null $registry = null, private TenantContext|false|null $tenant = null) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, string $actorId): void
    {
        \Messenger\Infrastructure\Composition\OwnerAdmission::require('community.application.messengerevents.publish');
        \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->events, \Edufy\Kernel\Events\EventBus::class)->publish(new $class(
            tenant: \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->tenant, TenantContext::class),
            registry: \Messenger\Infrastructure\Composition\OwnerAdmission::resolve($this->registry, \Edufy\Kernel\Events\EventRegistry::class),
            payload: $payload,
            actor: ['type' => 'user', 'id' => $actorId],
        ));
    }
}
