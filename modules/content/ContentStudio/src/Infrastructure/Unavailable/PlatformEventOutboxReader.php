<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Platform\EventOutboxReader;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: platform capability is not available in the content service until pending:B1.1; every call throws before any SQL/IO. */
final class PlatformEventOutboxReader implements EventOutboxReader
{
    public function payloadsByName(string $eventName): array
    {
        throw new CapabilityUnavailable('content.platform.event_outbox_reader.payloadsByName', 'platform', 'pending:B1.1');
    }
}
