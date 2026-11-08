<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AgenToolsPlatform\Core\Profiles\SessionPin;
use AgenToolsPlatform\Core\Profiles\UseBoundary;
use AiCore\Contracts\Profiles\PedagogicalRuntimePinPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailablePedagogicalRuntimePin implements PedagogicalRuntimePinPort
{
    public function recordPin(SessionPin $pin, string $compiledDigest): void
    {
        throw new CapabilityUnavailable(
            'ai.profiles.runtime_pin',
            'ai',
            'rp6_pedagogical_runtime_pin_unavailable',
        );
    }

    public function verifyBoundaryAdmission(
        string $sessionId,
        string $profileId,
        string $version,
        string $compiledDigest,
        UseBoundary $boundary,
    ): bool {
        throw new CapabilityUnavailable(
            'ai.profiles.runtime_pin',
            'ai',
            'rp6_pedagogical_runtime_pin_unavailable',
        );
    }
}
