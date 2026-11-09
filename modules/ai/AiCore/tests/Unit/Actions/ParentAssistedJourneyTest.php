<?php

declare(strict_types=1);

use AiCore\Application\AssistedProcess\AssistedProcessProposalService;
use AiCore\Infrastructure\Unavailable\Domain\UnavailableAssistedProcessProposal;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;
use Edufy\Runtime\CapabilityUnavailable;

it('composes package-assisted parent process views with data minimization and revokes access on consent or guardian link loss', function (): void {
    $unavailable = new AssistedProcessProposalService(new UnavailableAssistedProcessProposal);

    expect(fn () => $unavailable->composeView(
        schoolId: '01960000-0000-7000-8000-000000000003',
        processId: 'proc-parent-1',
        processKind: 'parent_progress_explanation',
        audience: 'parent',
        actorId: 'parent-1',
        studentId: 'student-1',
        operationId: 'op-p-1',
        factRevision: 'rev-1',
        nativeFacts: ['attendance_rate' => '95%'],
    ))->toThrow(CapabilityUnavailable::class, 'approved_parent_process_audience_policy_not_configured');

    $witness = new SyntheticP10ActionsWitnesses;
    $service = new AssistedProcessProposalService($witness);
    $schoolId = '01960000-0000-7000-8000-000000000003';

    $witness->grantGuardianAccess($schoolId, 'parent-1', 'student-1', visible: true, consent: true);

    $view = $service->composeView(
        schoolId: $schoolId,
        processId: 'proc-parent-1',
        processKind: 'parent_progress_explanation',
        audience: 'parent',
        actorId: 'parent-1',
        studentId: 'student-1',
        operationId: 'op-p-2',
        factRevision: 'rev-10',
        nativeFacts: [
            'attendance_summary' => 'Без пропусков за неделю',
            'homework_completed' => 4,
            'internal_teacher_note' => 'Внутренняя заметка учителя',
            'peer_comparison_ranking' => '3 из 28',
        ],
    );

    expect($view->status)->toBe('ready')
        ->and($view->dataMinimized)->toBeTrue()
        ->and($view->strippedSensitiveFields)->toContain('internal_teacher_note', 'peer_comparison_ranking')
        ->and($view->proposalPayload['facts'] ?? [])->not->toHaveKey('internal_teacher_note')
        ->and($view->proposalPayload['facts'] ?? [])->toHaveKey('attendance_summary');

    // Revoke student personal_data consent -> immediate refusal
    $witness->grantGuardianAccess($schoolId, 'parent-1', 'student-1', visible: true, consent: false);
    $revokedConsentView = $service->composeView(
        schoolId: $schoolId,
        processId: 'proc-parent-1',
        processKind: 'parent_progress_explanation',
        audience: 'parent',
        actorId: 'parent-1',
        studentId: 'student-1',
        operationId: 'op-p-3',
        factRevision: 'rev-10',
        nativeFacts: ['attendance_summary' => 'Без пропусков'],
    );
    expect($revokedConsentView->status)->toBe('consent_revoked')
        ->and($revokedConsentView->confirmable)->toBeFalse();
});
