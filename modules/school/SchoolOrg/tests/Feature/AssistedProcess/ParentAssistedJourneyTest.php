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

it('composes package-assisted parent process views over SchoolOrg native facts with data minimization and revokes access when guardian visibility ends', function (): void {
    $type = SchoolType::factory()->create();
    $network = SchoolNetwork::factory()->create();
    $school = School::factory()->create(['type_id' => $type->id, 'network_id' => $network->id]);
    $schoolId = (string) $school->id;

    $organizer = CanonicalAccount::factory()->create();
    $guardian = CanonicalAccount::factory()->create();
    $studentId = (string) Str::uuid7();

    /** @var SchoolEvent $event */
    $event = app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $organizer): SchoolEvent {
        return SchoolEvent::factory()->create([
            'school_id' => $schoolId,
            'organizer_id' => $organizer->id,
            'event_kind' => SchoolEventKind::ParentMeeting,
            'status' => SchoolEventStatus::Planned,
        ]);
    });

    $witness = new SyntheticP10SchoolProcessWitnesses;
    $witness->grantParentVisibility($schoolId, (string) $guardian->id, $studentId, allowed: true);
    app()->instance(SchoolAssistedProcessPort::class, $witness);

    app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), function () use ($schoolId, $event, $guardian, $studentId, $witness): void {
        $coordinator = app(SchoolAssistedProcessCoordinator::class);

        $view = $coordinator->composeProcessView(
            schoolId: $schoolId,
            processId: (string) $event->id,
            processKind: 'parent_meeting',
            audience: 'parent',
            actorId: (string) $guardian->id,
            studentId: $studentId,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-org-pm-1',
            ownerFacts: [
                'event_id' => (string) $event->id,
                'event_kind' => $event->event_kind->value,
                'individual_student_grades' => ['2', '5'],
                'internal_staff_comment' => 'Служебная пометка',
            ],
        );

        expect($view->status)->toBe('ready')
            ->and($view->dataMinimized)->toBeTrue()
            ->and($view->strippedFields)->toContain('individual_student_grades', 'internal_staff_comment')
            ->and($view->ownerFacts)->not->toHaveKey('individual_student_grades');

        $witness->grantParentVisibility($schoolId, (string) $guardian->id, $studentId, allowed: false);
        $denied = $coordinator->composeProcessView(
            schoolId: $schoolId,
            processId: (string) $event->id,
            processKind: 'parent_meeting',
            audience: 'parent',
            actorId: (string) $guardian->id,
            studentId: $studentId,
            operationId: (string) Str::uuid7(),
            factRevision: 'rev-org-pm-1',
            ownerFacts: ['event_id' => (string) $event->id],
        );
        expect($denied->status)->toBe('denied')
            ->and($denied->confirmable)->toBeFalse();
    });
});
