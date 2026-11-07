<?php

declare(strict_types=1);

use AiCore\Application\AssistedProcess\AssistedProcessProposalService;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;

it('composes school-assisted process proposals, keeps diagnostic preview non-confirmable under hold, and replays confirmed actions idempotently', function (): void {
    $witness = new SyntheticP10ActionsWitnesses;
    $service = new AssistedProcessProposalService($witness);
    $schoolId = '01960000-0000-7000-8000-000000000004';

    // Under hold -> preview is non-confirmable
    $witness->grantSchoolProcessActor($schoolId, 'homeroom-1', 'parent_meeting', allowed: true, confirmable: true, holdActive: true);
    $heldPreview = $service->composeView(
        schoolId: $schoolId,
        processId: 'proc-school-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        operationId: 'op-s-1',
        factRevision: 'rev-s-1',
        nativeFacts: ['agenda_topic' => 'Подготовка к четвертным контрольным'],
    );

    expect($heldPreview->status)->toBe('ready')
        ->and($heldPreview->confirmable)->toBeFalse();

    expect(fn () => $service->confirmAction(
        schoolId: $schoolId,
        processId: 'proc-school-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        operationId: 'op-s-confirm-held',
        factRevision: 'rev-s-1',
        proposalDigest: 'sha256:s-1',
        actionPayload: ['publish_agenda' => true],
    ))->toThrow(DomainException::class, 'SCHOOL_ASSISTED_ACTION_NONCONFIRMABLE_OR_HELD');

    // Release hold -> confirmable and idempotent replay works
    $witness->grantSchoolProcessActor($schoolId, 'homeroom-1', 'parent_meeting', allowed: true, confirmable: true, holdActive: false);
    $confirmed = $service->confirmAction(
        schoolId: $schoolId,
        processId: 'proc-school-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        operationId: 'op-s-confirm-1',
        factRevision: 'rev-s-1',
        proposalDigest: 'sha256:s-1',
        actionPayload: ['publish_agenda' => true],
    );
    $replayed = $service->confirmAction(
        schoolId: $schoolId,
        processId: 'proc-school-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        operationId: 'op-s-confirm-1',
        factRevision: 'rev-s-1',
        proposalDigest: 'sha256:s-1',
        actionPayload: ['publish_agenda' => true],
    );

    expect($confirmed->status)->toBe('action_confirmed')
        ->and($confirmed->replayed)->toBeFalse()
        ->and($replayed->replayed)->toBeTrue();
});
