<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Payloads of ContentStudio's own outbox events by name for detectors; served by the content service's own outbox carrier, without a Platform capability. */
interface EventOutboxReader
{
    public function payloadsByName(string $eventName): array;
}
