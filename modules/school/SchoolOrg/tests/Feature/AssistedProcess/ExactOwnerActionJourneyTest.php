<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SchoolOrg\Application\AssistedProcess\SchoolAssistedProcessCoordinator;
use SchoolOrg\Contracts\AssistedProcess\SchoolAssistedProcessPort;
use SchoolOrg\Domain\Enums\EventParticipantRole;
use SchoolOrg\Domain\Enums\EventParticipantStatus;
use SchoolOrg\Domain\Enums\SchoolEventKind;
use SchoolOrg\Domain\Enums\SchoolEventStatus;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolEvent;
use SchoolOrg\Domain\Models\SchoolEventParticipant;
use SchoolOrg\Domain\Models\SchoolNetwork;
use SchoolOrg\Domain\Models\SchoolType;
use SchoolOrg\Tests\Support\CanonicalAccount;
use SchoolOrg\Tests\Support\SyntheticP10SchoolProcessWitnesses;

uses(ServiceTestCase::class, CommittedDatabase::class);

it('applies, replays, reconciles lost commits, and revokes confirmed Action effects on SchoolOrg native tables over guarded PG16', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id]);
    $schoolId = (string) $school->id;

    $organizer = CanonicalAccount::factory()->create();
    $guardian = CanonicalAccount::factory()->create();

    /** @var array{event: SchoolEvent, participant: SchoolEventParticipant} $seeded */
    $seeded = app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $organizer, $guardian): array {
        $event = SchoolEvent::factory()->create([
            'school_id' => $schoolId,
            'organizer_id' => $organizer->id,
            'event_kind' => SchoolEventKind::ParentMeeting,
            'status' => SchoolEventStatus::Planned,
        ]);
        $participant = SchoolEventParticipant::factory()->create([
            'event_id' => $event->id,
            'user_id' => $guardian->id,
            'participant_role' => EventParticipantRole::Parent,
            'status' => EventParticipantStatus::Invited,
        ]);

        return compact('event', 'participant');
    });

    $witness = new SyntheticP10SchoolProcessWitnesses;
    $witness->grantParentVisibility($schoolId, (string) $guardian->id, '01960000-0000-7000-8000-000000000999', allowed: true);
    app()->instance(SchoolAssistedProcessPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $guardian, $seeded, $witness): void {
        $coordinator = app(SchoolAssistedProcessCoordinator::class);
        $processId = (string) $seeded['event']->id;
        $studentId = '01960000-0000-7000-8000-000000000999';

        // Inside-transaction call must fail closed before external IO
        DB::transaction(function () use ($coordinator, $schoolId, $processId, $guardian, $studentId): void {
            expect(fn () => $coordinator->applyConfirmedAction(
                schoolId: $schoolId,
                processId: $processId,
                processKind: 'parent_meeting',
                audience: 'parent',
                actorId: (string) $guardian->id,
                studentId: $studentId,
                actionId: 'act-rsvp-tx',
                operationId: 'op-rsvp-tx',
                factRevision: 'rev-1',
                proposalDigest: 'sha256:rsvp-tx',
                actionPayload: ['participant_rsvp' => 'confirmed'],
            ))->toThrow(DomainException::class, 'SCHOOL_ASSISTED_PROCESS_REQUIRES_NO_ENCLOSING_TRANSACTION');
        });

        $opId = (string) Str::uuid7();
        $applied = $coordinator->applyConfirmedAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'parent',
            actorId: (string) $guardian->id,
            studentId: $studentId,
            actionId: 'act-rsvp-1',
            operationId: $opId,
            factRevision: 'rev-1',
            proposalDigest: 'sha256:rsvp-1',
            actionPayload: ['participant_rsvp' => 'confirmed'],
            schoolEventId: $processId,
        );

        expect($applied->status)->toBe('effect_applied')
            ->and($applied->replayed)->toBeFalse()
            ->and(SchoolEventParticipant::query()->whereKey($seeded['participant']->id)->firstOrFail()->status)
            ->toBe(EventParticipantStatus::Confirmed);

        // Idempotent replay
        $replayed = $coordinator->applyConfirmedAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'parent',
            actorId: (string) $guardian->id,
            studentId: $studentId,
            actionId: 'act-rsvp-1',
            operationId: $opId,
            factRevision: 'rev-1',
            proposalDigest: 'sha256:rsvp-1',
            actionPayload: ['participant_rsvp' => 'confirmed'],
            schoolEventId: $processId,
        );
        expect($replayed->replayed)->toBeTrue();

        // Lost-commit reconciliation
        $lostOp = (string) Str::uuid7();
        $witness->seedLostCommitAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: 'parent_meeting',
            audience: 'parent',
            actorId: (string) $guardian->id,
            studentId: $studentId,
            actionId: 'act-rsvp-lost',
            operationId: $lostOp,
            factRevision: 'rev-2',
            proposalDigest: 'sha256:rsvp-lost',
            actionPayload: ['participant_rsvp' => 'confirmed'],
        );
        $recovered = $coordinator->reconcileAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: 'parent_meeting',
            actionId: 'act-rsvp-lost',
            operationId: $lostOp,
        );
        expect($recovered->recoveredFromLostCommit)->toBeTrue();

        // Revoke updates participant status to Declined
        $revoked = $coordinator->revokeAction(
            schoolId: $schoolId,
            processId: $processId,
            processKind: 'parent_meeting',
            actionId: 'act-rsvp-1',
            operationId: (string) Str::uuid7(),
            actorId: (string) $guardian->id,
            reason: 'Родитель отменил участие в собрании',
            schoolEventId: $processId,
        );
        expect($revoked->status)->toBe('effect_revoked')
            ->and(SchoolEventParticipant::query()->whereKey($seeded['participant']->id)->firstOrFail()->status)
            ->toBe(EventParticipantStatus::Declined);
    });
});
