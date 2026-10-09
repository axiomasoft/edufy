<?php

declare(strict_types=1);

namespace Messenger\Infrastructure\Unavailable;

use Edufy\Runtime\CapabilityUnavailable;
use Messenger\Application\Ports\Moderation\PrescreenGate;

/** A2.5: moderation capability is not available in the community service until pending:C5.1; every call throws before any SQL/IO. */
final class ModerationPrescreenGate implements PrescreenGate
{
    public function screen(array $request): array
    {
        throw new CapabilityUnavailable('community.moderation.prescreen_gate.screen', 'moderation', 'pending:C5.1');
    }

    public function resolveHeld(array $resolution): array
    {
        throw new CapabilityUnavailable('community.moderation.prescreen_gate.resolveHeld', 'moderation', 'pending:C5.1');
    }
}
