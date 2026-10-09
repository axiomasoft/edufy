<?php

declare(strict_types=1);

namespace Journal\Application\Marks;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;

final readonly class JournalEvents
{
    public function __construct(private EventBus $events, private EventRegistry $registry, private TenantContext $tenant) {}

    /**
     * @param  class-string<DomainEvent>  $class
     * @param  array<string, mixed>  $payload
     */
    public function publish(string $class, array $payload, string $actorId): void
    {
        $this->events->publish(new $class(tenant: $this->tenant, registry: $this->registry, payload: $payload, actor: ['type' => 'user', 'id' => $actorId]));
    }
}
