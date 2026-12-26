<?php

declare(strict_types=1);

namespace Messenger\Application;

use DateTimeImmutable;
use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Runtime\Composition\RuntimeOwnerAdmission;
use LogicException;

final readonly class MessengerEvents
{
    public function __construct(private EventBus|false|null $events = null, private EventRegistry|false|null $registry = null, private TenantContext|false|null $tenant = null) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, string $actorId, ?string $eventId = null,
        ?DateTimeImmutable $occurredAt = null): void
    {
        RuntimeOwnerAdmission::requireFor('community.application.messengerevents.publish', 'community');
        $events = RuntimeOwnerAdmission::resolveCollaborator($this->events, EventBus::class);
        $tenant = RuntimeOwnerAdmission::resolveCollaborator($this->tenant, TenantContext::class);
        $registry = RuntimeOwnerAdmission::resolveCollaborator($this->registry, EventRegistry::class);
        if (! $events instanceof EventBus || ! $tenant instanceof TenantContext || ! $registry instanceof EventRegistry) {
            throw new LogicException('MESSENGER_EVENT_OWNER_COMPOSITION_REQUIRED');
        }
        $events->publish(new $class(
            tenant: $tenant,
            registry: $registry,
            payload: $payload,
            actor: ['type' => 'user', 'id' => $actorId],
            eventId: $eventId,
            occurredAt: $occurredAt,
        ));
    }
}
