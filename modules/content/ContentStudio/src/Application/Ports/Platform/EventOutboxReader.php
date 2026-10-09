<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** A2.5 consumer port (platform capability, pending:B1.1): payloads of outbox events by name for detectors (replaces a direct Platform DomainEventOutbox query) */
interface EventOutboxReader
{
    public function payloadsByName(string $eventName): array;
}
