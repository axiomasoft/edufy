<?php

declare(strict_types=1);

namespace Contingent\Infrastructure\Unavailable;

use Contingent\Contracts\PrescreenPort;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Review A F2 (surfaced once StateMachinePort is bound, R2): the moderation prescreen of staff vetting is not available
 * in the school service until its wire client (pending:C1.1, moderation.prescreen.request); every call throws before
 * any SQL/IO. The vetting never proceeds on a missing verdict.
 */
final class ModerationPrescreenPort implements PrescreenPort
{
    public function start(array $verification): array
    {
        throw new CapabilityUnavailable('school.moderation.prescreen_port.start', 'moderation', 'pending:C1.1');
    }
}
