<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\Actions\ConfirmedActionEffectPort;
use AiCore\Contracts\Actions\ConfirmedActionEffectReceipt;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default production binding for qualified_actions_protocol downstream owner effects (P10 / I34).
 */
final class UnavailableConfirmedActionEffect implements ConfirmedActionEffectPort
{
    public function applyConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $proposalDigest,
        array $confirmedPayload,
    ): ConfirmedActionEffectReceipt {
        throw new CapabilityUnavailable(
            'ai.actions.confirmed_effect.apply',
            'ai',
            'qualified_actions_protocol_not_configured',
        );
    }

    public function reconcileConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
    ): ConfirmedActionEffectReceipt {
        throw new CapabilityUnavailable(
            'ai.actions.confirmed_effect.reconcile',
            'ai',
            'qualified_actions_protocol_not_configured',
        );
    }

    public function revokeConfirmedActionEffect(
        string $schoolId,
        string $actionId,
        string $taskId,
        string $operationId,
        string $ownerContour,
        string $targetObjectId,
        string $actorId,
        string $reason,
    ): ConfirmedActionEffectReceipt {
        throw new CapabilityUnavailable(
            'ai.actions.confirmed_effect.revoke',
            'ai',
            'qualified_actions_protocol_not_configured',
        );
    }
}
