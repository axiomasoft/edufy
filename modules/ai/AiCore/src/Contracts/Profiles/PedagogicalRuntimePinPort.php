<?php

declare(strict_types=1);

namespace AiCore\Contracts\Profiles;

use AgenToolsPlatform\Core\Profiles\SessionPin;
use AgenToolsPlatform\Core\Profiles\UseBoundary;

/**
 * RP6 & RP7: External agentools runtime session pin and boundary enforcement port.
 */
interface PedagogicalRuntimePinPort
{
    public function recordPin(SessionPin $pin, string $compiledDigest): void;

    public function verifyBoundaryAdmission(
        string $sessionId,
        string $profileId,
        string $version,
        string $compiledDigest,
        UseBoundary $boundary,
    ): bool;
}
