<?php

declare(strict_types=1);

use AiCore\Application\Actions\ConfirmedActionEffectOrchestrator;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;

it('enforces H07 in AiCore by refusing official grade inference from single action confirmation', function (): void {
    $witness = new SyntheticP10ActionsWitnesses;
    $orchestrator = new ConfirmedActionEffectOrchestrator($witness);
    $schoolId = '01960000-0000-7000-8000-000000000002';

    expect(fn () => $orchestrator->dispatchConfirmedEffect(
        schoolId: $schoolId,
        actionId: 'act-hw-1',
        taskId: 'task-hw-1',
        operationId: 'op-hw-1',
        ownerContour: 'journal.homework',
        targetObjectId: 'sub-1',
        actorId: 'teacher-1',
        proposalDigest: 'sha256:hw-1',
        confirmedPayload: [
            'suggested_value' => '5',
            'infer_official_grade' => true,
        ],
        verifyDurableTask: false,
    ))->toThrow(DomainException::class, 'H07_SINGLE_ACTION_APPROVAL_CANNOT_INFER_OFFICIAL_GRADE');

    $artifactReceipt = $orchestrator->dispatchConfirmedEffect(
        schoolId: $schoolId,
        actionId: 'act-hw-2',
        taskId: 'task-hw-2',
        operationId: 'op-hw-2',
        ownerContour: 'journal.homework',
        targetObjectId: 'sub-2',
        actorId: 'teacher-1',
        proposalDigest: 'sha256:hw-2',
        confirmedPayload: [
            'suggested_value' => '4',
            'summary' => 'Хорошее решение, проверьте шаг 2',
            'official_mark_value' => '4',
        ],
        verifyDurableTask: false,
    );

    expect($artifactReceipt->officialGradeInferred)->toBeFalse()
        ->and($artifactReceipt->ownerEffectPayload['artifact_status'] ?? null)->toBe('homework_ai_artifact_confirmed')
        ->and($artifactReceipt->ownerEffectPayload['requires_distinct_teacher_decision_h07'] ?? null)->toBeTrue()
        ->and($artifactReceipt->ownerEffectPayload)->not->toHaveKey('official_mark_value');
});
