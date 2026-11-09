<?php

declare(strict_types=1);

namespace SchoolOrg\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessView;

/**
 * Fail-closed default production binding for SchoolOrg package-assisted process views and confirmed actions (P10 / I34, I45).
 */
final readonly class UnavailableSchoolAssistedProcess implements SchoolAssistedProcessPort
{
    public function buildAssistedProcessView(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $operationId,
        string $factRevision,
        array $ownerFacts,
    ): SchoolAssistedProcessView {
        throw new CapabilityUnavailable(
            'school.assisted_process.view.build',
            'school',
            'approved_parent_process_audience_policy_not_configured',
        );
    }

    public function applyConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $audience,
        string $actorId,
        ?string $studentId,
        string $actionId,
        string $operationId,
        string $factRevision,
        string $proposalDigest,
        array $actionPayload,
    ): SchoolAssistedProcessView {
        throw new CapabilityUnavailable(
            'school.assisted_process.action.apply',
            'school',
            'qualified_actions_protocol_not_configured',
        );
    }

    public function reconcileConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
    ): SchoolAssistedProcessView {
        throw new CapabilityUnavailable(
            'school.assisted_process.action.reconcile',
            'school',
            'qualified_actions_protocol_not_configured',
        );
    }

    public function revokeConfirmedProcessAction(
        string $schoolId,
        string $processId,
        string $processKind,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
    ): SchoolAssistedProcessView {
        throw new CapabilityUnavailable(
            'school.assisted_process.action.revoke',
            'school',
            'qualified_actions_protocol_not_configured',
        );
    }
}
