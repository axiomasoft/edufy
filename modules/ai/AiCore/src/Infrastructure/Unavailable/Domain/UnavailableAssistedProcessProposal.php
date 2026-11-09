<?php

declare(strict_types=1);

namespace AiCore\Infrastructure\Unavailable\Domain;

use AiCore\Contracts\AssistedProcess\AssistedProcessProposalPort;
use AiCore\Contracts\AssistedProcess\AssistedProcessViewReceipt;
use Edufy\Runtime\CapabilityUnavailable;

/**
 * Fail-closed default production binding for package-assisted parent/school process views (P10 / I45).
 */
final class UnavailableAssistedProcessProposal implements AssistedProcessProposalPort
{
    public function composeAssistedProcessView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $nativeFacts,
    ): AssistedProcessViewReceipt {
        throw new CapabilityUnavailable(
            'ai.assisted_process.proposal.compose',
            'ai',
            'approved_parent_process_audience_policy_not_configured',
        );
    }

    public function confirmAssistedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
    ): AssistedProcessViewReceipt {
        throw new CapabilityUnavailable(
            'ai.assisted_process.proposal.confirm',
            'ai',
            'approved_parent_process_audience_policy_not_configured',
        );
    }
}
