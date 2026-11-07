<?php

declare(strict_types=1);

use AiCore\Application\Journey\OrchestrateTextLearningJourney;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('links predecessor and successor session tasks on guarded PG16 and continues student runtime turns without duplicate charge', function (): void {
    $school = aiLifecycleSchool();
    $student = UserRef::create();
    $predecessor = aiCreateTask($school->id, ['initiated_by' => $student->id]);
    $successor = aiCreateTask($school->id, ['initiated_by' => $student->id]);
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(TextLearningJourneyPort::class, $witness);

    aiInSchool($school->id, function () use ($school, $student, $predecessor, $successor): void {
        $service = app(OrchestrateTextLearningJourney::class);
        $service->admitAndStart(
            schoolId: $school->id,
            sessionId: (string) $predecessor->id,
            learnerId: $student->id,
            topicId: 'topic-ohm-law',
            selectionRevision: 'sel-rev-1',
            profileDigest: 'prof-ohm-v1',
            materialDigest: 'mat-ohm-v1',
            consentRef: 'consent-ohm',
            deploymentId: 'dep-ru-primary-v1',
        );
        $service->executeTurn(
            schoolId: $school->id,
            sessionId: (string) $predecessor->id,
            learnerId: $student->id,
            channelRef: 'chan:'.$predecessor->id,
            messageRef: 'msg-ohm-1',
            operationId: 'op-ohm-1',
            turnSequence: 1,
            studentMessage: 'Если U = 12 В и R = 4 Ом, то I = 3 А?',
            profileDigest: 'prof-ohm-v1',
            materialDigest: 'mat-ohm-v1',
            consentRef: 'consent-ohm',
            deploymentId: 'dep-ru-primary-v1',
        );

        $continued = $service->continueSession(
            schoolId: $school->id,
            predecessorSessionId: (string) $predecessor->id,
            successorSessionId: (string) $successor->id,
            learnerId: $student->id,
            operationId: 'op-continue-ohm',
            selectionRevision: 'sel-rev-2',
            profileDigest: 'prof-ohm-v2',
            materialDigest: 'mat-ohm-v2',
        );

        expect($continued->stage)->toBe('continued')
            ->and($continued->sessionId)->toBe((string) $successor->id)
            ->and($continued->turnSequence)->toBe(1)
            ->and($continued->settlementStatus)->toBe('no_turn_charge');
    });
});
