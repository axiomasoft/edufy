<?php

declare(strict_types=1);

namespace Journal\Contracts\HomeworkDecision;

interface HomeworkTeacherDecisionPort
{
    /**
     * Step 1 (I34): Apply a confirmed AI homework check action artifact to a Journal submission
     * WITHOUT inferring or recording an official grade (H07).
     *
     * @param  array<string, mixed>  $aiArtifactPayload
     */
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
    ): HomeworkTeacherDecisionReceipt;

    /**
     * Step 2 (H07 / I34): Qualify the distinct teacher homework decision predicate (H07).
     * An official mark is recorded ONLY when decisionKind === 'record_official_mark' with a distinct
     * decisionOperationId !== actionConfirmationOperationId and explicit teacher-selected value.
     */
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
    ): HomeworkTeacherDecisionReceipt;

    public function reconcileHomeworkActionOrDecision(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
    ): HomeworkTeacherDecisionReceipt;

    public function revokeHomeworkActionArtifact(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
    ): HomeworkTeacherDecisionReceipt;
}
