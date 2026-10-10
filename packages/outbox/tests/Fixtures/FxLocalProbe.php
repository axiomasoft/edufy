<?php

declare(strict_types=1);

namespace Edufy\Outbox\Tests\Fixtures;

use Edufy\Kernel\Events\EventEnvelopeData;

/** Local subscriber fx.local_probe: counts the effects it receives (one per (event_id, consumer_key) expected). */
final class FxLocalProbe
{
    /** @var list<string> */
    public static array $seen = [];

    public function handle(EventEnvelopeData $event): void
    {
        self::$seen[] = $event->eventId;
    }
}
