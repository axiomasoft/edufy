<?php

declare(strict_types=1);

namespace ContentStudio\Application\Ports\Platform;

/** Payloads of ContentStudio's own outbox events by name for detectors (A2.5 port; P12: served by the content service's own outbox carrier, not by Platform) */
interface EventOutboxReader
{
    public function payloadsByName(string $eventName): array;
}
