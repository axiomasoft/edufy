<?php

declare(strict_types=1);

use AiCore\Application\AssistedProcess\AssistedProcessProposalService;
use AiCore\Contracts\AssistedProcess\AssistedProcessProposalPort;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\SchoolRef;
use AiCore\Tests\Support\SyntheticP10ActionsWitnesses;
use AiCore\Tests\Support\UserRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('composes package-assisted parent process proposals on guarded PG16 with strict data minimization and refuses enclosing transactions or revoked consent', function (): void {
    $school = SchoolRef::create();
    $parent = UserRef::create();
    $student = UserRef::create();
    $witness = new SyntheticP10ActionsWitnesses;
    $witness->grantGuardianAccess($school->id, $parent->id, $student->id, visible: true, consent: true);
    app()->instance(AssistedProcessProposalPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $parent, $student, $witness): void {
        $service = app(AssistedProcessProposalService::class);
        $processId = (string) Str::uuid7();

        DB::transaction(function () use ($service, $school, $processId, $parent, $student): void {
            expect(fn () => $service->composeView(
                schoolId: $school->id,
                processId: $processId,
                processKind: 'parent_progress_explanation',
                audience: 'parent',
                actorId: $parent->id,
                studentId: $student->id,
                operationId: (string) Str::uuid7(),
                factRevision: 'rev-pg16-1',
                nativeFacts: ['attendance' => '100%'],
            ))->toThrow(DomainException::class, 'ASSISTED_PROCESS_REQUIRES_NO_ENCLOSING_TRANSACTION');
        });

        $view = $service->composeView(
            schoolId: $school->id,
            processId: $processId,
            processKind: 'parent_progress_explanation',
            audience: 'parent',
            actorId: $parent->id,
            studentId: $student->id,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-pg16-1',
            nativeFacts: [
                'attendance_summary' => 'Пропусков нет',
                'internal_teacher_note' => 'Внутренний комментарий',
                'other_students_grades' => ['4', '5'],
            ],
        );

        expect($view->status)->toBe('ready')
            ->and($view->dataMinimized)->toBeTrue()
            ->and($view->strippedSensitiveFields)->toContain('internal_teacher_note', 'other_students_grades')
            ->and($view->proposalPayload['facts'] ?? [])->not->toHaveKey('internal_teacher_note');

        $witness->grantGuardianAccess($school->id, $parent->id, $student->id, visible: false, consent: true);
        expect(fn () => $service->confirmAction(
            schoolId: $school->id,
            processId: $processId,
            processKind: 'parent_progress_explanation',
            audience: 'parent',
            actorId: $parent->id,
            studentId: $student->id,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-pg16-1',
            proposalDigest: 'sha256:parent-confirm',
            actionPayload: ['acknowledged' => true],
        ))->toThrow(DomainException::class, 'PARENT_ASSISTED_ACTION_AUTHORITY_OR_CONSENT_REVOKED');
    });
});
