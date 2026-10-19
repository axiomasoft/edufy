<?php

declare(strict_types=1);

namespace Edufy\Runtime\Unavailable;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Runtime\CapabilityUnavailable;

/** Default kernel event bus: fails closed before SQL/IO without an owner-local binding, never silently drops events. */
final class UnavailableEventBus implements EventBus
{
    public function publish(DomainEvent $event): never
    {
        throw new CapabilityUnavailable('runtime.events.publish', 'runtime', 'owner_binding_unconfigured');
    }
}
