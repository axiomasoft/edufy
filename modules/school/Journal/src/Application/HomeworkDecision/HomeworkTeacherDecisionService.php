<?php

declare(strict_types=1);

namespace Journal\Application\HomeworkDecision;

use DomainException;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Journal\Application\Homework\ResolveSubmissionTerm;
use Journal\Application\Ports\Files\ArchiveAttachments;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionPort;
use Journal\Contracts\HomeworkDecision\HomeworkTeacherDecisionReceipt;
use Journal\Contracts\JournalException;
use Journal\Contracts\MarkInput;
use Journal\Contracts\MarkWriter;
use Journal\Domain\Models\Assignment;
use Journal\Domain\Models\Submission;
use Journal\Policies\JournalPolicy;

/**
 * P10 (I34, H07): Qualifies the distinct Journal homework teacher decision predicate (H07)
 * without inferring official grades from single action approvals, plus exact confirmed Action -> owner effect
 * with status, reconcile, replay, revoke, and lost-commit recovery.
 */
final readonly class HomeworkTeacherDecisionService
{
    private const ALLOWED_DECISION_KINDS = [
        'feedback_only',
        'return_for_revision',
        'record_official_mark',
    ];

    public function __construct(
        private HomeworkTeacherDecisionPort $decisionPort,
        private ?TenantContext $tenant = null,
        private ?JournalPolicy $policy = null,
        private ?MarkWriter $marks = null,
        private ?StateMachinePort $machine = null,
        private ?ResolveSubmissionTerm $terms = null,
        private ?ArchiveAttachments $archives = null,
    ) {}

    /**
     * Step 1: Apply confirmed AI homework check action artifact to submission.
     * H07 guarantee: NEVER records an official Mark on jrn_marks from a single action approval.
     *
     * @param  array<string, mixed>  $aiArtifactPayload
     */
    public function applyConfirmedActionArtifact(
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
        bool $persistToSubmission = false,
    ): HomeworkTeacherDecisionReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        if (($aiArtifactPayload['auto_record_mark'] ?? false) === true
            || ($aiArtifactPayload['infer_official_grade'] ?? false) === true) {
            throw new DomainException('H07_SINGLE_ACTION_APPROVAL_CANNOT_INFER_OFFICIAL_GRADE');
        }

        $receipt = $this->decisionPort->applyConfirmedHomeworkActionArtifact(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $assignmentId,
            studentId: $studentId,
            actorId: $actorId,
            aiTaskId: $aiTaskId,
            actionId: $actionId,
            operationId: $operationId,
            proposalDigest: $proposalDigest,
            aiArtifactPayload: $aiArtifactPayload,
        );

        if ($receipt->officialMarkRecorded || $receipt->officialMarkId !== null) {
            throw new DomainException('H07_VIOLATION_ARTIFACT_CONFIRMATION_RECORDED_OFFICIAL_MARK');
        }

        if ($persistToSubmission && ! $receipt->replayed) {
            DB::transaction(function () use ($submissionId, $actorId, $aiTaskId, $actionId, $operationId, $proposalDigest, $aiArtifactPayload): void {
                $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
                $assignment = Assignment::query()->findOrFail($submission->assignment_id);
                ($this->policy ?? app(JournalPolicy::class))->write(actorId: $actorId, subjectId: $assignment->classSubjectId());

                $feedbackPayload = is_array($submission->ai_feedback) ? $submission->ai_feedback : [];
                $feedbackPayload['confirmed_action_id'] = $actionId;
                $feedbackPayload['confirmed_operation_id'] = $operationId;
                $feedbackPayload['proposal_digest'] = $proposalDigest;
                $feedbackPayload['summary'] = $aiArtifactPayload['summary'] ?? 'AI check artifact confirmed';
                $feedbackPayload['h07_awaiting_teacher_decision'] = true;

                Submission::query()->whereKey($submissionId)->update([
                    'ai_task_id' => $aiTaskId,
                    'ai_feedback' => $feedbackPayload,
                    'ai_suggested_value' => isset($aiArtifactPayload['suggested_value']) && is_string($aiArtifactPayload['suggested_value'])
                        ? $aiArtifactPayload['suggested_value']
                        : $submission->ai_suggested_value,
                ]);

                if ($submission->status->value === 'submitted') {
                    ($this->machine ?? app(StateMachinePort::class))->fire(
                        edge: 'submission.ai_checked',
                        subjectType: 'submission',
                        subjectId: $submissionId,
                        actorId: null,
                    );
                }
            });
        }

        return $receipt;
    }

    /**
     * Step 2 (H07): Execute the distinct teacher homework decision predicate.
     * Requires a separate decisionOperationId !== actionConfirmationOperationId.
     */
    public function decideHomeworkOutcome(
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
        ?string $markValue = null,
        ?string $teacherFeedback = null,
        bool $persistToJournal = false,
    ): HomeworkTeacherDecisionReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        if (! in_array($decisionKind, self::ALLOWED_DECISION_KINDS, true)) {
            throw new DomainException('H07_INVALID_HOMEWORK_DECISION_KIND');
        }
        if ($actionConfirmationOperationId === '' || $decisionOperationId === '' || $actionConfirmationOperationId === $decisionOperationId) {
            throw new DomainException('H07_DISTINCT_TEACHER_DECISION_OPERATION_REQUIRED');
        }
        if ($decisionKind === 'record_official_mark' && ($markValue === null || trim($markValue) === '')) {
            throw new DomainException('H07_EXPLICIT_TEACHER_MARK_VALUE_REQUIRED');
        }
        if ($decisionKind !== 'record_official_mark' && $markValue !== null) {
            throw new DomainException('H07_NON_GRADE_DECISION_MUST_NOT_CARRY_MARK_VALUE');
        }

        $receipt = $this->decisionPort->recordDistinctTeacherHomeworkDecision(
            schoolId: $schoolId,
            submissionId: $submissionId,
            assignmentId: $assignmentId,
            studentId: $studentId,
            actorId: $actorId,
            aiTaskId: $aiTaskId,
            actionId: $actionId,
            actionConfirmationOperationId: $actionConfirmationOperationId,
            decisionOperationId: $decisionOperationId,
            decisionDigest: $decisionDigest,
            decisionKind: $decisionKind,
            markValue: $markValue,
            teacherFeedback: $teacherFeedback,
        );

        if ($persistToJournal && ! $receipt->replayed) {
            return DB::transaction(function () use (
                $submissionId,
                $actorId,
                $aiTaskId,
                $decisionKind,
                $markValue,
                $teacherFeedback,
                $receipt,
            ): HomeworkTeacherDecisionReceipt {
                $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
                $assignment = Assignment::query()->findOrFail($submission->assignment_id);
                $policy = $this->policy ?? app(JournalPolicy::class);
                $subject = $policy->write(actorId: $actorId, subjectId: $assignment->classSubjectId());
                $machine = $this->machine ?? app(StateMachinePort::class);

                if ($submission->status->value === 'ai_checked') {
                    $machine->fire(
                        edge: 'submission.review_ai',
                        subjectType: 'submission',
                        subjectId: $submissionId,
                        actorId: $actorId,
                    );
                } elseif ($submission->status->value === 'submitted') {
                    $machine->fire(
                        edge: 'submission.review_without_ai',
                        subjectType: 'submission',
                        subjectId: $submissionId,
                        actorId: $actorId,
                    );
                }

                if ($decisionKind !== 'record_official_mark') {
                    Submission::query()->whereKey($submissionId)->update([
                        'reviewed_by' => $actorId,
                        'reviewed_at' => now(),
                        'teacher_feedback' => $teacherFeedback,
                    ]);

                    return $receipt;
                }

                if ($subject->scaleId === null) {
                    throw new JournalException('Преподаванию не назначена шкала оценивания.');
                }

                $termId = ($this->terms ?? app(ResolveSubmissionTerm::class))->resolve(assignment: $assignment, submission: $submission);
                $mark = ($this->marks ?? app(MarkWriter::class))->recordAiConfirmed(
                    input: new MarkInput(
                        studentId: $submission->student_id,
                        classSubjectId: $assignment->classSubjectId(),
                        kind: 'homework',
                        value: (string) $markValue,
                        scaleId: $subject->scaleId,
                        classSessionId: $assignment->class_session_id,
                        termId: $termId,
                        comment: $teacherFeedback,
                        assignmentId: $assignment->id,
                        submissionId: $submission->id,
                    ),
                    actorId: $actorId,
                    aiTaskId: $aiTaskId,
                );

                Submission::query()->whereKey($submissionId)->update([
                    'mark_id' => $mark->id,
                    'reviewed_by' => $actorId,
                    'reviewed_at' => now(),
                    'teacher_feedback' => $teacherFeedback,
                ]);

                $machine->fire(
                    edge: 'submission.return',
                    subjectType: 'submission',
                    subjectId: $submissionId,
                    actorId: $actorId,
                );
                ($this->archives ?? app(ArchiveAttachments::class))->archive(
                    attachableType: Submission::class,
                    attachableId: $submissionId,
                );

                return new HomeworkTeacherDecisionReceipt(
                    schoolId: $receipt->schoolId,
                    submissionId: $receipt->submissionId,
                    assignmentId: $receipt->assignmentId,
                    studentId: $receipt->studentId,
                    actorId: $receipt->actorId,
                    aiTaskId: $receipt->aiTaskId,
                    actionId: $receipt->actionId,
                    operationId: $receipt->operationId,
                    stage: 'official_mark_recorded',
                    decisionKind: $decisionKind,
                    h07PredicateQualified: true,
                    officialMarkRecorded: true,
                    officialMarkId: $mark->id,
                    officialMarkValue: $mark->value,
                    teacherFeedback: $teacherFeedback,
                    replayed: false,
                    recoveredFromLostCommit: false,
                    metadata: $receipt->metadata,
                );
            });
        }

        return $receipt;
    }

    public function reconcile(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
    ): HomeworkTeacherDecisionReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        return $this->decisionPort->reconcileHomeworkActionOrDecision(
            schoolId: $schoolId,
            submissionId: $submissionId,
            actionId: $actionId,
            operationId: $operationId,
        );
    }

    public function revokeActionArtifact(
        string $schoolId,
        string $submissionId,
        string $actionId,
        string $operationId,
        string $actorId,
        string $reason,
        bool $persistToSubmission = false,
    ): HomeworkTeacherDecisionReceipt {
        $this->assertNoEnclosingTransaction();
        $this->assertSchoolContext($schoolId);

        if (trim($reason) === '') {
            throw new DomainException('HOMEWORK_ACTION_REVOKE_REASON_REQUIRED');
        }

        if ($persistToSubmission) {
            $submission = Submission::query()->whereKey($submissionId)->firstOrFail();
            if ($submission->status->value === 'returned' || $submission->mark_id !== null) {
                throw new DomainException('HOMEWORK_ACTION_CANNOT_REVOKE_AFTER_OFFICIAL_RETURN');
            }
        }

        $receipt = $this->decisionPort->revokeHomeworkActionArtifact(
            schoolId: $schoolId,
            submissionId: $submissionId,
            actionId: $actionId,
            operationId: $operationId,
            actorId: $actorId,
            reason: $reason,
        );

        if ($persistToSubmission) {
            DB::transaction(function () use ($submissionId, $reason): void {
                $submission = Submission::query()->whereKey($submissionId)->lockForUpdate()->firstOrFail();
                $feedback = is_array($submission->ai_feedback) ? $submission->ai_feedback : [];
                $feedback['artifact_revoked'] = true;
                $feedback['revoked_reason'] = $reason;
                Submission::query()->whereKey($submissionId)->update([
                    'ai_feedback' => $feedback,
                ]);
            });
        }

        return $receipt;
    }

    private function assertNoEnclosingTransaction(): void
    {
        if (DB::getFacadeRoot() !== null && DB::transactionLevel() > 0) {
            throw new DomainException('HOMEWORK_DECISION_REQUIRES_NO_ENCLOSING_TRANSACTION');
        }
    }

    private function assertSchoolContext(string $schoolId): void
    {
        $stored = $this->tenant?->key()->storedId();
        if ($stored !== null && $stored !== $schoolId) {
            throw new DomainException('HOMEWORK_DECISION_TENANT_MISMATCH');
        }
    }
}
