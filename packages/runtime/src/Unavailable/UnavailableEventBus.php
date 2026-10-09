<?php

declare(strict_types=1);

namespace Edufy\Runtime\Unavailable;

use Edufy\Kernel\Events\DomainEvent;
use Edufy\Kernel\Events\EventBus;
use Edufy\Runtime\CapabilityUnavailable;

/** Interim until the owner-local outbox bus of B1.1 (pending:B1.1): fails closed before any SQL/IO, never drops an event silently. */
final class UnavailableEventBus implements EventBus
{
    public function publish(DomainEvent $event): never
    {
        throw new CapabilityUnavailable('runtime.events.publish', 'runtime', 'pending:B1.1');
    }
}
