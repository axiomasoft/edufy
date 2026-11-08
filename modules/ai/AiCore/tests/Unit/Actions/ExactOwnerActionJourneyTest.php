<?php

declare(strict_types=1);

use AiCore\Application\Actions\ConfirmedActionEffectOrchestrator;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableConfirmedActionEffect;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('fails closed when qualified_actions_protocol port is unconfigured and handles replay, reconcile, lost-commit, and revoke via synthetic witness', function (): void {
    $unavailable = new ConfirmedActionEffectOrchestrator(new UnavailableConfirmedActionEffect);

    expect(fn () => $unavailable->dispatchConfirmedEffect(
        schoolId: '01960000-0000-7000-8000-000000000001',
        actionId: 'act-1',
        taskId: 'task-1',
        operationId: 'op-1',
        ownerContour: 'school.process',
        targetObjectId: 'proc-1',
        actorId: 'actor-1',
        proposalDigest: 'sha256:prop-1',
        confirmedPayload: ['step' => 'bind_agenda'],
        verifyDurableTask: false,
    ))->toThrow(CapabilityUnavailable::class, 'qualified_actions_protocol_not_configured');

    $witness = new SyntheticP10ActionsWitnesses;
    $orchestrator = new ConfirmedActionEffectOrchestrator($witness);
    $schoolId = '01960000-0000-7000-8000-000000000001';

    $first = $orchestrator->dispatchConfirmedEffect(
        schoolId: $schoolId,
        actionId: 'act-100',
        taskId: 'task-100',
        operationId: 'op-100',
        ownerContour: 'school.process',
        targetObjectId: 'proc-100',
        actorId: 'actor-100',
        proposalDigest: 'sha256:prop-100',
        confirmedPayload: ['agenda' => 'Итоги четверти'],
        verifyDurableTask: false,
    );

    expect($first->effectStatus)->toBe('applied')
        ->and($first->replayed)->toBeFalse()
        ->and($first->officialGradeInferred)->toBeFalse()
        ->and($first->metadata['witness'] ?? null)->toBe(SyntheticP10ActionsWitnesses::WITNESS_KIND);

    // Idempotent replay with same operationId + digest
    $replay = $orchestrator->dispatchConfirmedEffect(
        schoolId: $schoolId,
        actionId: 'act-100',
        taskId: 'task-100',
        operationId: 'op-100',
        ownerContour: 'school.process',
        targetObjectId: 'proc-100',
        actorId: 'actor-100',
        proposalDigest: 'sha256:prop-100',
        confirmedPayload: ['agenda' => 'Итоги четверти'],
        verifyDurableTask: false,
    );
    expect($replay->replayed)->toBeTrue()
        ->and($replay->ownerReceiptRef)->toBe($first->ownerReceiptRef);

    // Digest mismatch on same operationId fails closed
    expect(fn () => $orchestrator->dispatchConfirmedEffect(
        schoolId: $schoolId,
        actionId: 'act-100',
        taskId: 'task-100',
        operationId: 'op-100',
        ownerContour: 'school.process',
        targetObjectId: 'proc-100',
        actorId: 'actor-100',
        proposalDigest: 'sha256:tampered',
        confirmedPayload: ['agenda' => 'Подмена'],
        verifyDurableTask: false,
    ))->toThrow(DomainException::class, 'CONFIRMED_ACTION_OPERATION_DIGEST_MISMATCH');

    // Lost-commit recovery via reconcileEffect
    $witness->seedLostCommitEffect(
        schoolId: $schoolId,
        actionId: 'act-lost',
        taskId: 'task-lost',
        operationId: 'op-lost',
        ownerContour: 'school.process',
        targetObjectId: 'proc-lost',
        actorId: 'actor-100',
        proposalDigest: 'sha256:lost',
        ownerPayload: ['recovered' => true],
    );
    $recovered = $orchestrator->reconcileEffect(
        schoolId: $schoolId,
        actionId: 'act-lost',
        taskId: 'task-lost',
        operationId: 'op-lost',
        ownerContour: 'school.process',
        targetObjectId: 'proc-lost',
    );
    expect($recovered->effectStatus)->toBe('applied')
        ->and($recovered->recoveredFromLostCommit)->toBeTrue();

    // Revoke confirmed action effect
    $revoked = $orchestrator->revokeEffect(
        schoolId: $schoolId,
        actionId: 'act-100',
        taskId: 'task-100',
        operationId: 'op-revoke-100',
        ownerContour: 'school.process',
        targetObjectId: 'proc-100',
        actorId: 'actor-100',
        reason: 'Отозвано инициатором до публикации протокола',
        verifyDurableTask: false,
    );
    expect($revoked->effectStatus)->toBe('revoked')
        ->and($revoked->reason)->toContain('Отозвано');
});
