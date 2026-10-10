<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** A2.5 consumer port: payloads of the content service's own outbox events by name for detectors (replaces a direct Platform DomainEventOutbox query; B1.1: served by the owner-local outbox, Infrastructure/Outbox/OwnEventOutboxReader). */
interface EventOutboxReader
{
    public function payloadsByName(string $eventName): array;
}
