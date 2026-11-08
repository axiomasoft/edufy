<?php

declare(strict_types=1);

namespace Journal\Infrastructure\Unavailable\Domain;

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionReceipt;

/**
 * Fail-closed default production binding for homework_result_artifact_decision_protocol (P10 / I34, H07).
 */
final readonly class UnavailableHomeworkTeacherDecision implements HomeworkTeacherDecisionPort
{
    public function applyConfirmedHomeworkActionArtifact(
        string $schoolId,
        string $submissionId,
        string $assignmentId,
        string $studentId,
        string $actorId,
        string $aiTaskId,
        string $actionId,
        string $operationId,
        string $proposalDigest,
        array $aiArtifactPayload,
    ): HomeworkTeacherDecisionReceipt {
        throw new CapabilityUnavailable(
            'school.journal.homework_decision.apply_artifact',
            'school',
            'homework_result_artifact_decision_protocol_not_configured',
        );
    }

    public function recordDistinctTeacherHomeworkDecision(
        string $schoolId,
        string $submissionId,
        string $assignmentId,
        string $studentId,
        string $actorId,
        string $aiTaskId,
        string $actionId,
        string $actionConfirmationOperationId,
        string $decisionOperationId,
        string $decisionDigest,
        string $decisionKind,
        ?string $markValue,
        ?string $teacherFeedback,
    ): HomeworkTeacherDecisionReceipt {
        throw new CapabilityUnavailable(
            'school.journal.homework_decision.record_decision',
            'school',
            'homework_result_artifact_decision_protocol_not_configured',
        );
    }

    public function reconcileHomeworkActionOrDecision(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
    ): HomeworkTeacherDecisionReceipt {
        throw new CapabilityUnavailable(
            'school.journal.homework_decision.reconcile',
            'school',
            'homework_result_artifact_decision_protocol_not_configured',
        );
    }

    public function revokeHomeworkActionArtifact(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
    ): HomeworkTeacherDecisionReceipt {
        throw new CapabilityUnavailable(
            'school.journal.homework_decision.revoke',
            'school',
            'homework_result_artifact_decision_protocol_not_configured',
        );
    }
}
