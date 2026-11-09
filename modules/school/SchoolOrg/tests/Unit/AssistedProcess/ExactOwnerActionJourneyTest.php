<?php

declare(strict_types=1);

use Edufy\Runtime\CapabilityUnavailable;
use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Infrastructure\Unavailable\Domain\UnavailableSchoolAssistedProcess;
use SchoolOrg\Tests\Support\SyntheticP10SchoolProcessWitnesses;

it('fails closed on unconfigured qualified_actions_protocol and handles replay, reconcile, lost-commit recovery, and revoke in SchoolOrg', function (): void {
    $unavailable = new SchoolAssistedProcessCoordinator(new UnavailableSchoolAssistedProcess);

    expect(fn () => $unavailable->applyConfirmedAction(
        schoolId: '01960000-0000-7000-8000-000000000010',
        processId: 'proc-org-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'staff-1',
        studentId: null,
        actionId: 'act-org-1',
        operationId: 'op-org-1',
        factRevision: 'rev-1',
        proposalDigest: 'sha256:org-1',
        actionPayload: ['agenda_ready' => true],
    ))->toThrow(CapabilityUnavailable::class, 'qualified_actions_protocol_not_configured');

    $witness = new SyntheticP10SchoolProcessWitnesses;
    $coordinator = new SchoolAssistedProcessCoordinator($witness);
    $schoolId = '01960000-0000-7000-8000-000000000010';
    $witness->grantStaffProcessAuthority($schoolId, 'staff-1', 'parent_meeting', role: 'homeroom', allowed: true, confirmable: true);

    $applied = $coordinator->applyConfirmedAction(
        schoolId: $schoolId,
        processId: 'proc-org-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'staff-1',
        studentId: null,
        actionId: 'act-org-1',
        operationId: 'op-org-1',
        factRevision: 'rev-1',
        proposalDigest: 'sha256:org-1',
        actionPayload: ['agenda_ready' => true],
    );
    $replayed = $coordinator->applyConfirmedAction(
        schoolId: $schoolId,
        processId: 'proc-org-1',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'staff-1',
        studentId: null,
        actionId: 'act-org-1',
        operationId: 'op-org-1',
        factRevision: 'rev-1',
        proposalDigest: 'sha256:org-1',
        actionPayload: ['agenda_ready' => true],
    );

    expect($applied->status)->toBe('effect_applied')
        ->and($applied->replayed)->toBeFalse()
        ->and($replayed->replayed)->toBeTrue();

    // Lost-commit reconciliation
    $witness->seedLostCommitAction(
        schoolId: $schoolId,
        processId: 'proc-org-2',
        processKind: 'parent_meeting',
        audience: 'school_staff',
        actorId: 'staff-1',
        studentId: null,
        actionId: 'act-org-lost',
        operationId: 'op-org-lost',
        factRevision: 'rev-2',
        proposalDigest: 'sha256:org-lost',
        actionPayload: ['agenda_ready' => true],
    );
    $reconciled = $coordinator->reconcileAction(
        schoolId: $schoolId,
        processId: 'proc-org-2',
        processKind: 'parent_meeting',
        actionId: 'act-org-lost',
        operationId: 'op-org-lost',
    );
    expect($reconciled->status)->toBe('effect_applied')
        ->and($reconciled->recoveredFromLostCommit)->toBeTrue();

    // Revoke
    $revoked = $coordinator->revokeAction(
        schoolId: $schoolId,
        processId: 'proc-org-1',
        processKind: 'parent_meeting',
        actionId: 'act-org-1',
        operationId: 'op-org-revoke-1',
        actorId: 'staff-1',
        reason: 'Перенос даты собрания',
    );
    expect($revoked->status)->toBe('effect_revoked');
});
