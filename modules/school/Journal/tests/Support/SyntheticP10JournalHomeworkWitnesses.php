<?php

declare(strict_types=1);

namespace Journal\Tests\Support;

use DomainException;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionReceipt;

/**
 * SYNTHETIC test witness for P10 (I34, H07) in Journal:
 * Distinct Journal homework teacher decision predicate (H07) and confirmed Action -> owner effect lifecycle.
 */
final class SyntheticP10JournalHomeworkWitnesses implements HomeworkTeacherDecisionPort
{
    public const string WITNESS_KIND = 'SYNTHETIC_JOURNAL_HOMEWORK_DECISION_P10_WITNESS';

    /** @var array<string, array{digest: string, receipt: HomeworkTeacherDecisionReceipt}> */
    private array $operations = [];

    /** @var array<string, HomeworkTeacherDecisionReceipt> */
    private array $artifactsBySubmissionAction = [];

    /** @var array<string, HomeworkTeacherDecisionReceipt> */
    private array $decisionsBySubmission = [];

    public function seedLostCommitDecision(
        string $schoolId,
        string $submissionId,
        string $assignmentId,
        string $studentId,
        string $actorId,
        string $aiTaskId,
        string $actionId,
        string $operationId,
        string $decisionDigest,
        string $decisionKind,
        ?string $officialMarkId = null,
        ?string $officialMarkValue = null,
        ?string $teacherFeedback = null,
    ): void {
        $receipt = new HomeworkTeacherDecisionReceipt(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $assignmentId,
            studentId: $studentId,
            actorId: $actorId,
            aiTaskId: $aiTaskId,
            actionId: $actionId,
            operationId: $operationId,
            stage: $decisionKind === 'record_official_mark' ? 'official_mark_recorded' : 'teacher_decision_recorded',
            decisionKind: $decisionKind,
            h07PredicateQualified: true,
            officialMarkRecorded: $decisionKind === 'record_official_mark',
            officialMarkId: $officialMarkId,
            officialMarkValue: $officialMarkValue,
            teacherFeedback: $teacherFeedback,
            replayed: false,
            recoveredFromLostCommit: true,
            metadata: ['witness' => self::WITNESS_KIND],
        );
        $this->operations[$operationId] = ['digest' => $decisionDigest, 'receipt' => $receipt];
        $this->decisionsBySubmission["{$schoolId}:{$submissionId}"] = $receipt;
    }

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
        if (isset($this->operations[$operationId])) {
            $existing = $this->operations[$operationId];
            if ($existing['digest'] !== $proposalDigest) {
                throw new DomainException('HOMEWORK_ACTION_OPERATION_DIGEST_MISMATCH');
            }
            $prev = $existing['receipt'];

            return new HomeworkTeacherDecisionReceipt(
                schoolId: $prev->schoolId,
                submissionId: $prev->submissionId,
                assignmentId: $prev->assignmentId,
                studentId: $prev->studentId,
                actorId: $prev->actorId,
                aiTaskId: $prev->aiTaskId,
                actionId: $prev->actionId,
                operationId: $prev->operationId,
                stage: $prev->stage,
                decisionKind: $prev->decisionKind,
                h07PredicateQualified: $prev->h07PredicateQualified,
                officialMarkRecorded: false,
                officialMarkId: null,
                officialMarkValue: null,
                teacherFeedback: $prev->teacherFeedback,
                replayed: true,
                recoveredFromLostCommit: $prev->recoveredFromLostCommit,
                reason: $prev->reason,
                metadata: $prev->metadata,
            );
        }

        $key = "{$schoolId}:{$submissionId}:{$actionId}";
        if (isset($this->artifactsBySubmissionAction[$key]) && $this->artifactsBySubmissionAction[$key]->stage === 'artifact_revoked') {
            throw new DomainException('HOMEWORK_ACTION_ALREADY_REVOKED');
        }

        $receipt = new HomeworkTeacherDecisionReceipt(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $assignmentId,
            studentId: $studentId,
            actorId: $actorId,
            aiTaskId: $aiTaskId,
            actionId: $actionId,
            operationId: $operationId,
            stage: 'artifact_confirmed_awaiting_h07_decision',
            decisionKind: 'artifact_only',
            h07PredicateQualified: false,
            officialMarkRecorded: false,
            officialMarkId: null,
            officialMarkValue: null,
            teacherFeedback: null,
            replayed: false,
            recoveredFromLostCommit: false,
            metadata: [
                'witness' => self::WITNESS_KIND,
                'suggested_value' => $aiArtifactPayload['suggested_value'] ?? null,
            ],
        );

        $this->operations[$operationId] = ['digest' => $proposalDigest, 'receipt' => $receipt];
        $this->artifactsBySubmissionAction[$key] = $receipt;

        return $receipt;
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
        if (isset($this->operations[$decisionOperationId])) {
            $existing = $this->operations[$decisionOperationId];
            if ($existing['digest'] !== $decisionDigest) {
                throw new DomainException('HOMEWORK_DECISION_OPERATION_DIGEST_MISMATCH');
            }
            $prev = $existing['receipt'];

            return new HomeworkTeacherDecisionReceipt(
                schoolId: $prev->schoolId,
                submissionId: $prev->submissionId,
                assignmentId: $prev->assignmentId,
                studentId: $prev->studentId,
                actorId: $prev->actorId,
                aiTaskId: $prev->aiTaskId,
                actionId: $prev->actionId,
                operationId: $prev->operationId,
                stage: $prev->stage,
                decisionKind: $prev->decisionKind,
                h07PredicateQualified: $prev->h07PredicateQualified,
                officialMarkRecorded: $prev->officialMarkRecorded,
                officialMarkId: $prev->officialMarkId,
                officialMarkValue: $prev->officialMarkValue,
                teacherFeedback: $prev->teacherFeedback,
                replayed: true,
                recoveredFromLostCommit: $prev->recoveredFromLostCommit,
                reason: $prev->reason,
                metadata: $prev->metadata,
            );
        }

        $key = "{$schoolId}:{$submissionId}:{$actionId}";
        $artifact = $this->artifactsBySubmissionAction[$key] ?? null;
        if ($artifact === null || $artifact->stage === 'artifact_revoked') {
            throw new DomainException('H07_REQUIRES_ACTIVE_CONFIRMED_HOMEWORK_ARTIFACT');
        }
        if ($artifact->operationId !== $actionConfirmationOperationId) {
            throw new DomainException('H07_ACTION_CONFIRMATION_OPERATION_MISMATCH');
        }

        $isOfficialMark = $decisionKind === 'record_official_mark';
        $receipt = new HomeworkTeacherDecisionReceipt(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $assignmentId,
            studentId: $studentId,
            actorId: $actorId,
            aiTaskId: $aiTaskId,
            actionId: $actionId,
            operationId: $decisionOperationId,
            stage: $isOfficialMark ? 'official_mark_authorized' : 'teacher_decision_recorded',
            decisionKind: $decisionKind,
            h07PredicateQualified: true,
            officialMarkRecorded: $isOfficialMark,
            officialMarkId: $isOfficialMark ? "synth-mark:{$submissionId}" : null,
            officialMarkValue: $markValue,
            teacherFeedback: $teacherFeedback,
            replayed: false,
            recoveredFromLostCommit: false,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->operations[$decisionOperationId] = ['digest' => $decisionDigest, 'receipt' => $receipt];
        $this->decisionsBySubmission["{$schoolId}:{$submissionId}"] = $receipt;

        return $receipt;
    }

    public function reconcileHomeworkActionOrDecision(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
    ): HomeworkTeacherDecisionReceipt {
        if (isset($this->operations[$operationId])) {
            return $this->operations[$operationId]['receipt'];
        }
        if (isset($this->decisionsBySubmission["{$schoolId}:{$submissionId}"])) {
            return $this->decisionsBySubmission["{$schoolId}:{$submissionId}"];
        }
        $key = "{$schoolId}:{$submissionId}:{$actionId}";
        if (isset($this->artifactsBySubmissionAction[$key])) {
            return $this->artifactsBySubmissionAction[$key];
        }

        return new HomeworkTeacherDecisionReceipt(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: 'unknown',
            studentId: 'unknown',
            actorId: 'unknown',
            aiTaskId: 'unknown',
            actionId: $actionId,
            operationId: $operationId,
            stage: 'not_applied',
            decisionKind: 'none',
            h07PredicateQualified: false,
            officialMarkRecorded: false,
            reason: 'homework_action_or_decision_not_found',
            metadata: ['witness' => self::WITNESS_KIND],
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
        if (isset($this->decisionsBySubmission["{$schoolId}:{$submissionId}"])
            && $this->decisionsBySubmission["{$schoolId}:{$submissionId}"]->officialMarkRecorded) {
            throw new DomainException('HOMEWORK_ACTION_CANNOT_REVOKE_AFTER_OFFICIAL_MARK');
        }

        $key = "{$schoolId}:{$submissionId}:{$actionId}";
        $existing = $this->artifactsBySubmissionAction[$key] ?? null;

        $revoked = new HomeworkTeacherDecisionReceipt(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $existing?->assignmentId ?? 'unknown',
            studentId: $existing?->studentId ?? 'unknown',
            actorId: $actorId,
            aiTaskId: $existing?->aiTaskId ?? 'unknown',
            actionId: $actionId,
            operationId: $operationId,
            stage: 'artifact_revoked',
            decisionKind: 'revoked',
            h07PredicateQualified: false,
            officialMarkRecorded: false,
            reason: $reason,
            metadata: ['witness' => self::WITNESS_KIND],
        );

        $this->artifactsBySubmissionAction[$key] = $revoked;
        $this->operations[$operationId] = ['digest' => 'revoked', 'receipt' => $revoked];

        return $revoked;
    }
}
