<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Observations\HumanHandoffReceiverPort;
use Edufy\Runtime\CapabilityUnavailable;

final readonly class UnavailableHumanHandoffReceiver implements HumanHandoffReceiverPort
{
    public function submitHandoff(
        string $handoffKey,
        string $sessionId,
        string $contextKind,
        ?string $schoolId,
        string $recipientId,
        string $purpose,
        array $summary,
        string $confirmationDigest,
    ): array {
        throw new CapabilityUnavailable(
            'ai.observations.human_handoff_receiver',
            'notifications',
            'oh6_human_handoff_receiver_unavailable',
        );
    }

    public function queryHandoffStatus(string $handoffKey): array
    {
        throw new CapabilityUnavailable(
            'ai.observations.human_handoff_receiver',
            'notifications',
            'oh6_human_handoff_receiver_unavailable',
        );
    }

    public function withdrawHandoff(string $handoffKey, string $reason): array
    {
        throw new CapabilityUnavailable(
            'ai.observations.human_handoff_receiver',
            'notifications',
            'oh6_human_handoff_receiver_unavailable',
        );
    }
}
