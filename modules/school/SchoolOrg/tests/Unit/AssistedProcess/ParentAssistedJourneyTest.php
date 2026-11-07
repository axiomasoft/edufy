<?php

declare(strict_types=1);

use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Tests\Support\SyntheticP10SchoolProcessWitnesses;

it('strips non-minimized fields from parent process views in SchoolOrg and refuses revoked guardian visibility', function (): void {
    $witness = new SyntheticP10SchoolProcessWitnesses;
    $coordinator = new SchoolAssistedProcessCoordinator($witness);
    $schoolId = '01960000-0000-7000-8000-000000000011';

    $witness->grantParentVisibility($schoolId, 'parent-1', 'student-1', allowed: true);

    $view = $coordinator->composeProcessView(
        schoolId: $schoolId,
        processId: 'proc-parent-mtg-1',
        processKind: 'parent_meeting',
        audience: 'parent',
        actorId: 'parent-1',
        studentId: 'student-1',
        operationId: 'op-pm-view-1',
        factRevision: 'rev-pm-1',
        ownerFacts: [
            'meeting_title' => 'Родительское собрание 7А',
            'individual_student_grades' => ['5', '3'],
            'peer_student_names' => ['Иванов', 'Петров'],
        ],
    );

    expect($view->status)->toBe('ready')
        ->and($view->dataMinimized)->toBeTrue()
        ->and($view->strippedFields)->toContain('individual_student_grades', 'peer_student_names')
        ->and($view->ownerFacts)->not->toHaveKey('individual_student_grades');

    $witness->grantParentVisibility($schoolId, 'parent-1', 'student-1', allowed: false);
    $denied = $coordinator->composeProcessView(
        schoolId: $schoolId,
        processId: 'proc-parent-mtg-1',
        processKind: 'parent_meeting',
        audience: 'parent',
        actorId: 'parent-1',
        studentId: 'student-1',
        operationId: 'op-pm-view-2',
        factRevision: 'rev-pm-1',
        ownerFacts: ['meeting_title' => 'Родительское собрание 7А'],
    );

    expect($denied->status)->toBe('denied')
        ->and($denied->confirmable)->toBeFalse();
});
