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
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

afterEach(function (): void {
    app(TenantContext::class)->clear();
});

it('composes package-assisted school process proposals on guarded PG16, enforces non-confirmable previews under hold, and blocks H07 grade inference', function (): void {
    $school = SchoolRef::create();
    $homeroom = UserRef::create();
    $witness = new SyntheticP10ActionsWitnesses;
    $witness->grantSchoolProcessActor($school->id, $homeroom->id, 'parent_meeting', allowed: true, confirmable: true, holdActive: true);
    app()->instance(AssistedProcessProposalPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $school->id), function () use ($school, $homeroom, $witness): void {
        $service = app(AssistedProcessProposalService::class);
        $processId = (string) Str::uuid7();

        $preview = $service->composeView(
            schoolId: $school->id,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: $homeroom->id,
            studentId: null,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-school-pg16-1',
            nativeFacts: [
                'agenda' => 'Организация проектной недели',
                'raw_prompt_telemetry' => 'tokens=412',
            ],
        );

        expect($preview->status)->toBe('ready')
            ->and($preview->confirmable)->toBeFalse()
            ->and($preview->strippedSensitiveFields)->toContain('raw_prompt_telemetry');

        $witness->grantSchoolProcessActor($school->id, $homeroom->id, 'parent_meeting', allowed: true, confirmable: true, holdActive: false);

        expect(fn () => $service->confirmAction(
            schoolId: $school->id,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: $homeroom->id,
            studentId: null,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-school-pg16-1',
            proposalDigest: 'sha256:bad-grade',
            actionPayload: ['infer_official_grade' => true],
        ))->toThrow(DomainException::class, 'H07_ASSISTED_PROCESS_CANNOT_INFER_OFFICIAL_GRADE');

        $opId = (string) Str::uuid7();
        $confirmed = $service->confirmAction(
            schoolId: $school->id,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: $homeroom->id,
            studentId: null,
            operationId: $opId,
            factRevision: 'rev-school-pg16-1',
            proposalDigest: 'sha256:school-pg16-ok',
            actionPayload: ['publish_agenda' => true],
        );
        expect($confirmed->status)->toBe('action_confirmed')
            ->and($confirmed->confirmable)->toBeTrue();
    });
});
