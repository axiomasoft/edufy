<?php

declare(strict_types=1);

use Journal\Application\HomeworkDecision\HomeworkTeacherDecisionService;
use Journal\Tests\Support\SyntheticP10JournalHomeworkWitnesses;

it('qualifies the H07 distinct Journal homework teacher decision predicate without inferring official grades from single action approvals', function (): void {
    $witness = new SyntheticP10JournalHomeworkWitnesses;
    $service = new HomeworkTeacherDecisionService($witness);
    $schoolId = '01960000-0000-7000-8000-000000000021';

    // Step 1: Confirm AI check artifact -> NEVER records an official mark
    $artifact = $service->applyConfirmedActionArtifact(
        schoolId: $schoolId,
        submissionId: 'sub-h07-1',
        assignmentId: 'asg-h07-1',
        studentId: 'stu-h07-1',
        actorId: 'tch-h07-1',
        aiTaskId: 'task-h07-1',
        actionId: 'act-h07-1',
        operationId: 'op-action-confirm-1',
        proposalDigest: 'sha256:prop-h07-1',
        aiArtifactPayload: ['suggested_value' => '5', 'summary' => 'Предложена 5'],
    );
    expect($artifact->officialMarkRecorded)->toBeFalse()
        ->and($artifact->officialMarkId)->toBeNull();

    // H07 violation: reusing actionConfirmationOperationId as decisionOperationId is rejected!
    expect(fn () => $service->decideHomeworkOutcome(
        schoolId: $schoolId,
        submissionId: 'sub-h07-1',
        assignmentId: 'asg-h07-1',
        studentId: 'stu-h07-1',
        actorId: 'tch-h07-1',
        aiTaskId: 'task-h07-1',
        actionId: 'act-h07-1',
        actionConfirmationOperationId: 'op-action-confirm-1',
        decisionOperationId: 'op-action-confirm-1',
        decisionDigest: 'sha256:dec-same',
        decisionKind: 'record_official_mark',
        markValue: '5',
    ))->toThrow(DomainException::class, 'H07_DISTINCT_TEACHER_DECISION_OPERATION_REQUIRED');

    // H07 feedback_only decision qualifies H07 without recording an official grade
    $feedbackOnly = $service->decideHomeworkOutcome(
        schoolId: $schoolId,
        submissionId: 'sub-h07-1',
        assignmentId: 'asg-h07-1',
        studentId: 'stu-h07-1',
        actorId: 'tch-h07-1',
        aiTaskId: 'task-h07-1',
        actionId: 'act-h07-1',
        actionConfirmationOperationId: 'op-action-confirm-1',
        decisionOperationId: 'op-decision-feedback-1',
        decisionDigest: 'sha256:dec-fb-1',
        decisionKind: 'feedback_only',
        markValue: null,
        teacherFeedback: 'Принято без выставления оценки в журнал',
    );
    expect($feedbackOnly->h07PredicateQualified)->toBeTrue()
        ->and($feedbackOnly->officialMarkRecorded)->toBeFalse()
        ->and($feedbackOnly->officialMarkId)->toBeNull();

    // Step 2 for sub-h07-2: distinct teacher decision with explicit teacher-chosen markValue ('4' instead of AI suggested '5')
    $service->applyConfirmedActionArtifact(
        schoolId: $schoolId,
        submissionId: 'sub-h07-2',
        assignmentId: 'asg-h07-2',
        studentId: 'stu-h07-1',
        actorId: 'tch-h07-1',
        aiTaskId: 'task-h07-2',
        actionId: 'act-h07-2',
        operationId: 'op-action-confirm-2',
        proposalDigest: 'sha256:prop-h07-2',
        aiArtifactPayload: ['suggested_value' => '5'],
    );

    $officialDecision = $service->decideHomeworkOutcome(
        schoolId: $schoolId,
        submissionId: 'sub-h07-2',
        assignmentId: 'asg-h07-2',
        studentId: 'stu-h07-1',
        actorId: 'tch-h07-1',
        aiTaskId: 'task-h07-2',
        actionId: 'act-h07-2',
        actionConfirmationOperationId: 'op-action-confirm-2',
        decisionOperationId: 'op-decision-official-2',
        decisionDigest: 'sha256:dec-off-2',
        decisionKind: 'record_official_mark',
        markValue: '4',
        teacherFeedback: 'Учитель поставил 4 после собственной проверки',
    );

    expect($officialDecision->h07PredicateQualified)->toBeTrue()
        ->and($officialDecision->officialMarkRecorded)->toBeTrue()
        ->and($officialDecision->officialMarkValue)->toBe('4');
});
