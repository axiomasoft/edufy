<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Str;
use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Enums\SchoolEventStatus;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\SyntheticP10SchoolProcessWitnesses;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('coordinates school-assisted internal process views and refuses official grade inference (H07) or confirmation while hold is active on guarded PG16', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id]);
    $schoolId = (string) $school->id;

    $homeroom = CanonicalAccount::factory()->create();

    /** @var SchoolEvent $event */
    $event = app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $homeroom): SchoolEvent {
        return SchoolEvent::factory()->create([
            'school_id' => $schoolId,
            'organizer_id' => $homeroom->id,
            'event_kind' => SchoolEventKind::ParentMeeting,
            'status' => SchoolEventStatus::Planned,
        ]);
    });

    $witness = new SyntheticP10SchoolProcessWitnesses;
    $witness->grantStaffProcessAuthority($schoolId, (string) $homeroom->id, 'parent_meeting', role: 'homeroom', allowed: true, confirmable: true, holdActive: true);
    app()->instance(SchoolAssistedProcessPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $event, $homeroom, $witness): void {
        $coordinator = app(SchoolAssistedProcessCoordinator::class);

        $heldView = $coordinator->composeProcessView(
            schoolId: $schoolId,
            processId: (string) $event->id,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: (string) $homeroom->id,
            studentId: null,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-staff-1',
            ownerFacts: ['agenda' => 'Анализ посещаемости параллели'],
        );
        expect($heldView->status)->toBe('ready')
            ->and($heldView->confirmable)->toBeFalse();

        $witness->grantStaffProcessAuthority($schoolId, (string) $homeroom->id, 'parent_meeting', role: 'homeroom', allowed: true, confirmable: true, holdActive: false);

        expect(fn () => $coordinator->applyConfirmedAction(
            schoolId: $schoolId,
            processId: (string) $event->id,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: (string) $homeroom->id,
            studentId: null,
            actionId: 'act-grade-attempt',
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-staff-1',
            proposalDigest: 'sha256:bad-grade',
            actionPayload: ['infer_official_grade' => true],
        ))->toThrow(DomainException::class, 'H07_SCHOOL_PROCESS_CANNOT_INFER_OFFICIAL_GRADE');

        $confirmed = $coordinator->applyConfirmedAction(
            schoolId: $schoolId,
            processId: (string) $event->id,
            processKind: 'parent_meeting',
            audience: 'school_staff',
            actorId: (string) $homeroom->id,
            studentId: null,
            actionId: 'act-agenda-1',
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-staff-1',
            proposalDigest: 'sha256:agenda-1',
            actionPayload: ['agenda_published' => true],
        );
        expect($confirmed->status)->toBe('effect_applied')
            ->and($confirmed->confirmable)->toBeTrue();
    });
});
