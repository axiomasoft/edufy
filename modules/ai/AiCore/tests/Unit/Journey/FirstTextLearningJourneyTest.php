<?php

declare(strict_types=1);

use AiCore\Infrastructure\Unavailable\Domain\UnavailableTextLearningJourney;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when approved deployment and provider credentials are not configured', function (): void {
    $unavailable = new UnavailableTextLearningJourney;

    expect(fn () => $unavailable->admitDeploymentAndStartJourney(
        schoolId: 'school-p09-1',
        sessionId: 'sess-1',
        learnerId: 'student-1',
        topicId: 'topic-quadratic',
        selectionRevision: 'sel-rev-1',
        profileDigest: 'prof-digest-1',
        materialDigest: 'mat-digest-1',
        consentRef: 'consent-1',
        deploymentId: 'dep-ru-primary-v1',
    ))->toThrow(CapabilityUnavailable::class, 'approved_deployment_and_provider_credentials_not_configured');
});

it('connects teacher profile/material digests and student turn/history to an admitted deployment idempotently', function (): void {
    $witness = new SyntheticP09TextJourneyWitnesses;

    $admitted = $witness->admitDeploymentAndStartJourney(
        schoolId: 'school-p09-1',
        sessionId: 'sess-1',
        learnerId: 'student-1',
        topicId: 'topic-quadratic',
        selectionRevision: 'sel-rev-1',
        profileDigest: 'prof-digest-v2',
        materialDigest: 'mat-digest-v4',
        consentRef: 'consent-1',
        deploymentId: 'dep-ru-primary-v1',
    );

    expect($admitted->stage)->toBe('admitted')
        ->and($admitted->metadata['witness'])->toBe(SyntheticP09TextJourneyWitnesses::WITNESS_KIND);

    $turn1 = $witness->executeStudentTurn(
        schoolId: 'school-p09-1',
        sessionId: 'sess-1',
        learnerId: 'student-1',
        channelRef: 'chan:sess-1',
        messageRef: 'msg-1',
        operationId: 'op-turn-1',
        turnSequence: 1,
        studentMessage: 'Как найти дискриминант?',
        profileDigest: 'prof-digest-v2',
        materialDigest: 'mat-digest-v4',
        consentRef: 'consent-1',
        deploymentId: 'dep-ru-primary-v1',
    );

    $replayed = $witness->executeStudentTurn(
        schoolId: 'school-p09-1',
        sessionId: 'sess-1',
        learnerId: 'student-1',
        channelRef: 'chan:sess-1',
        messageRef: 'msg-1',
        operationId: 'op-turn-1',
        turnSequence: 1,
        studentMessage: 'Как найти дискриминант?',
        profileDigest: 'prof-digest-v2',
        materialDigest: 'mat-digest-v4',
        consentRef: 'consent-1',
        deploymentId: 'dep-ru-primary-v1',
    );

    expect($turn1->stage)->toBe('turn_completed')
        ->and($turn1->replayed)->toBeFalse()
        ->and($replayed->replayed)->toBeTrue()
        ->and($replayed->replyMessageRef)->toBe($turn1->replyMessageRef);

    $history = $witness->readJourneyHistoryAndStatus('school-p09-1', 'sess-1', 'student-1', 'chan:sess-1');
    expect($history['turns'])->toHaveCount(1)
        ->and($history['turns'][0]['profile_digest'])->toBe('prof-digest-v2')
        ->and($history['turns'][0]['material_digest'])->toBe('mat-digest-v4');

    // Unadmitted deployment fails closed
    $witness->admitDeployment('dep-unapproved', false);
    $refused = $witness->admitDeploymentAndStartJourney(
        schoolId: 'school-p09-1',
        sessionId: 'sess-2',
        learnerId: 'student-1',
        topicId: 'topic-quadratic',
        selectionRevision: 'sel-rev-1',
        profileDigest: 'prof-digest-v2',
        materialDigest: 'mat-digest-v4',
        consentRef: 'consent-1',
        deploymentId: 'dep-unapproved',
    );
    expect($refused->stage)->toBe('refused')
        ->and($refused->reason)->toBe('deployment_not_admitted');
});
