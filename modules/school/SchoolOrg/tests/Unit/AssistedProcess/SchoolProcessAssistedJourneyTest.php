<?php

declare(strict_types=1);

use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Tests\Support\SyntheticP10SchoolProcessWitnesses;

it('enforces staff process authority and non-confirmable diagnostic preview under hold in SchoolOrg', function (): void {
    $witness = new SyntheticP10SchoolProcessWitnesses;
    $coordinator = new SchoolAssistedProcessCoordinator($witness);
    $schoolId = '01960000-0000-7000-8000-000000000012';

    $witness->grantStaffProcessAuthority($schoolId, 'homeroom-1', 'class_term_report', role: 'homeroom', allowed: true, confirmable: false, holdActive: true);

    $preview = $coordinator->composeProcessView(
        schoolId: $schoolId,
        processId: 'proc-rep-1',
        processKind: 'class_term_report',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        operationId: 'op-rep-1',
        factRevision: 'rev-rep-1',
        ownerFacts: ['attendance_completeness' => 'partial'],
    );

    expect($preview->status)->toBe('ready')
        ->and($preview->confirmable)->toBeFalse();

    expect(fn () => $coordinator->applyConfirmedAction(
        schoolId: $schoolId,
        processId: 'proc-rep-1',
        processKind: 'class_term_report',
        audience: 'school_staff',
        actorId: 'homeroom-1',
        studentId: null,
        actionId: 'act-rep-1',
        operationId: 'op-rep-confirm-1',
        factRevision: 'rev-rep-1',
        proposalDigest: 'sha256:rep-1',
        actionPayload: ['approve_report' => true],
    ))->toThrow(DomainException::class, 'SCHOOL_PROCESS_ACTION_NOT_CONFIRMABLE');
});
