<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Outbox;

use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use Edufy\Outbox\OutboxReader;

/**
 * B1.1: ModuleStatusChanged is ContentStudio's own event, so the detector reads the content service's OWN owner-local
 * outbox (edufy/outbox) — no Platform capability is involved (replaces the A2.5 Unavailable adapter).
 */
final readonly class OwnEventOutboxReader implements EventOutboxReader
{
    public function __construct(private OutboxReader $outbox) {}

    public function payloadsByName(string $eventName): array
    {
        return $this->outbox->payloadsByName($eventName);
    }
}
