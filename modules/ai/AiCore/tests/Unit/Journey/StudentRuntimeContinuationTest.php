<?php

declare(strict_types=1);

use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;

it('continues a student text learning session across successor session boundaries while preserving turn history and profile digests', function (): void {
    $witness = new SyntheticP09TextJourneyWitnesses;

    $witness->admitDeploymentAndStartJourney(
        schoolId: 'school-p09-cont',
        sessionId: 'sess-pred-1',
        learnerId: 'student-cont-1',
        topicId: 'topic-vectors',
        selectionRevision: 'sel-rev-1',
        profileDigest: 'prof-vectors-v1',
        materialDigest: 'mat-vectors-v1',
        consentRef: 'consent-cont-1',
        deploymentId: 'dep-ru-primary-v1',
    );

    $witness->executeStudentTurn(
        schoolId: 'school-p09-cont',
        sessionId: 'sess-pred-1',
        learnerId: 'student-cont-1',
        channelRef: 'chan:sess-pred-1',
        messageRef: 'msg-v1',
        operationId: 'op-v1',
        turnSequence: 1,
        studentMessage: 'Сложение векторов по правилу треугольника',
        profileDigest: 'prof-vectors-v1',
        materialDigest: 'mat-vectors-v1',
        consentRef: 'consent-cont-1',
        deploymentId: 'dep-ru-primary-v1',
    );

    $continued = $witness->continueJourneySession(
        schoolId: 'school-p09-cont',
        predecessorSessionId: 'sess-pred-1',
        successorSessionId: 'sess-succ-2',
        learnerId: 'student-cont-1',
        operationId: 'op-cont-2',
        selectionRevision: 'sel-rev-2',
        profileDigest: 'prof-vectors-v2',
        materialDigest: 'mat-vectors-v2',
    );

    expect($continued->stage)->toBe('continued')
        ->and($continued->turnSequence)->toBe(1)
        ->and($continued->settlementStatus)->toBe('no_turn_charge')
        ->and($continued->metadata['predecessor_session_id'])->toBe('sess-pred-1');

    $succHistory = $witness->readJourneyHistoryAndStatus('school-p09-cont', 'sess-succ-2', 'student-cont-1', 'chan:sess-succ-2');
    expect($succHistory['turns'])->toHaveCount(1)
        ->and($succHistory['status'])->toBe('active_continued');
});
