<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use Journal\Application\HomeworkDecision\HomeworkTeacherDecisionService;
use Journal\Infrastructure\Unavailable\Domain\UnavailableHomeworkTeacherDecision;
use Journal\Tests\Support\SyntheticP10JournalHomeworkWitnesses;

it('fails closed on unconfigured homework_result_artifact_decision_protocol and handles replay, reconcile, lost-commit, and revoke in Journal', function (): void {
    $unavailable = new HomeworkTeacherDecisionService(new UnavailableHomeworkTeacherDecision);

    expect(fn () => $unavailable->applyConfirmedActionArtifact(
        schoolId: '01960000-0000-7000-8000-000000000020',
        submissionId: 'sub-1',
        assignmentId: 'asg-1',
        studentId: 'stu-1',
        actorId: 'tch-1',
        aiTaskId: 'task-1',
        actionId: 'act-1',
        operationId: 'op-1',
        proposalDigest: 'sha256:hw-1',
        aiArtifactPayload: ['suggested_value' => '5'],
    ))->toThrow(CapabilityUnavailable::class, 'homework_result_artifact_decision_protocol_not_configured');

    $witness = new SyntheticP10JournalHomeworkWitnesses;
    $service = new HomeworkTeacherDecisionService($witness);
    $schoolId = '01960000-0000-7000-8000-000000000020';

    $applied = $service->applyConfirmedActionArtifact(
        schoolId: $schoolId,
        submissionId: 'sub-10',
        assignmentId: 'asg-10',
        studentId: 'stu-10',
        actorId: 'tch-10',
        aiTaskId: 'task-10',
        actionId: 'act-10',
        operationId: 'op-act-10',
        proposalDigest: 'sha256:hw-10',
        aiArtifactPayload: ['suggested_value' => '4', 'summary' => 'Почти верно'],
    );
    $replayed = $service->applyConfirmedActionArtifact(
        schoolId: $schoolId,
        submissionId: 'sub-10',
        assignmentId: 'asg-10',
        studentId: 'stu-10',
        actorId: 'tch-10',
        aiTaskId: 'task-10',
        actionId: 'act-10',
        operationId: 'op-act-10',
        proposalDigest: 'sha256:hw-10',
        aiArtifactPayload: ['suggested_value' => '4', 'summary' => 'Почти верно'],
    );

    expect($applied->stage)->toBe('artifact_confirmed_awaiting_h07_decision')
        ->and($applied->officialMarkRecorded)->toBeFalse()
        ->and($applied->h07PredicateQualified)->toBeFalse()
        ->and($replayed->replayed)->toBeTrue();

    // Lost-commit recovery via reconcile
    $witness->seedLostCommitDecision(
        schoolId: $schoolId,
        submissionId: 'sub-lost',
        assignmentId: 'asg-lost',
        studentId: 'stu-10',
        actorId: 'tch-10',
        aiTaskId: 'task-lost',
        actionId: 'act-lost',
        operationId: 'op-lost',
        decisionDigest: 'sha256:lost-dec',
        decisionKind: 'record_official_mark',
        officialMarkId: 'mark-lost-1',
        officialMarkValue: '5',
        teacherFeedback: 'Отлично',
    );
    $recovered = $service->reconcile(
        schoolId: $schoolId,
        submissionId: 'sub-lost',
        actionId: 'act-lost',
        operationId: 'op-lost',
    );
    expect($recovered->recoveredFromLostCommit)->toBeTrue()
        ->and($recovered->officialMarkRecorded)->toBeTrue()
        ->and($recovered->officialMarkId)->toBe('mark-lost-1');

    // Revoke before official mark decision
    $revoked = $service->revokeActionArtifact(
        schoolId: $schoolId,
        submissionId: 'sub-10',
        actionId: 'act-10',
        operationId: 'op-revoke-10',
        actorId: 'tch-10',
        reason: 'Ученик загрузил исправленный вариант до выставления оценки',
    );
    expect($revoked->stage)->toBe('artifact_revoked');
});
