<?php

declare(strict_types=1);

use AiCore\Application\Journey\OrchestrateTextLearningJourney;
use AiCore\Contracts\Journey\TextLearningJourneyPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SyntheticP09TextJourneyWitnesses;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Lifecycle/support.php';

uses(ServiceTestCase::class, CommittedRunDatabase::class);

beforeEach(function (): void {
    seedAiDurableLifecycle();
});

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('executes the first end-to-end teacher/student text learning journey on guarded PG16 and refuses enclosing transactions', function (): void {
    $school = aiLifecycleSchool();
    $student = UserRef::create();
    $task = aiCreateTask($school->id, ['initiated_by' => $student->id]);
    $sessionId = (string) $task->id;
    $witness = new SyntheticP09TextJourneyWitnesses;
    app()->instance(TextLearningJourneyPort::class, $witness);

    aiInSchool($school->id, function () use ($school, $student, $sessionId): void {
        $service = app(OrchestrateTextLearningJourney::class);

        // Inside-transaction call must fail closed before external IO
        DB::transaction(function () use ($service, $school, $sessionId, $student): void {
            expect(fn () => $service->admitAndStart(
                schoolId: $school->id,
                sessionId: $sessionId,
                learnerId: $student->id,
                topicId: 'topic-pythagoras',
                selectionRevision: 'sel-rev-1',
                profileDigest: 'prof-digest-pg16',
                materialDigest: 'mat-digest-pg16',
                consentRef: 'consent-pg16',
                deploymentId: 'dep-ru-primary-v1',
            ))->toThrow(DomainException::class, 'TEXT_JOURNEY_REQUIRES_NO_ENCLOSING_TRANSACTION');
        });

        $admitted = $service->admitAndStart(
            schoolId: $school->id,
            sessionId: $sessionId,
            learnerId: $student->id,
            topicId: 'topic-pythagoras',
            selectionRevision: 'sel-rev-1',
            profileDigest: 'prof-digest-pg16',
            materialDigest: 'mat-digest-pg16',
            consentRef: 'consent-pg16',
            deploymentId: 'dep-ru-primary-v1',
        );

        $opId = (string) Str::uuid7();
        $turn = $service->executeTurn(
            schoolId: $school->id,
            sessionId: $sessionId,
            learnerId: $student->id,
            channelRef: 'chan:'.$sessionId,
            messageRef: 'msg-turn-1',
            operationId: $opId,
            turnSequence: 1,
            studentMessage: 'Гипотенуза равна корню из суммы квадратов катетов: 9 + 16 = 25, значит 5?',
            profileDigest: 'prof-digest-pg16',
            materialDigest: 'mat-digest-pg16',
            consentRef: 'consent-pg16',
            deploymentId: 'dep-ru-primary-v1',
        );

        expect($admitted->stage)->toBe('admitted')
            ->and($turn->stage)->toBe('turn_completed')
            ->and($turn->settlementStatus)->toBe('captured')
            ->and($turn->replyText)->toContain('prof-dig')
            ->and($turn->replyText)->toContain('mat-dige');

        $history = $service->readHistoryAndStatus(
            schoolId: $school->id,
            sessionId: $sessionId,
            learnerId: $student->id,
            channelRef: 'chan:'.$sessionId,
        );
        expect($history['turns'])->toHaveCount(1)
            ->and($history['turns'][0]['operation_id'])->toBe($opId);
    });
});
