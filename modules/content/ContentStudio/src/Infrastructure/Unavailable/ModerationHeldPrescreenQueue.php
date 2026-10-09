<?php

declare(strict_types=1);

namespace ContentStudio\Infrastructure\Unavailable;

use ContentStudio\Application\Ports\Moderation\HeldPrescreenQueue;
use Edufy\Runtime\CapabilityUnavailable;

/** A2.5: moderation capability is not available in the content service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationHeldPrescreenQueue implements HeldPrescreenQueue
{
    public function enqueue(array $request): array
    {
        throw new CapabilityUnavailable('content.moderation.held_prescreen_queue.enqueue', 'moderation', 'pending:C5.1');
    }
}
