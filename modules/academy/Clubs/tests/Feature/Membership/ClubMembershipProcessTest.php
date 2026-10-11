<?php

declare(strict_types=1);

use Clubs\Application\Ports\Identity\StudentAgeReader;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Contracts\ClubLeadership;
use Clubs\Contracts\ClubMembershipService;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Infrastructure\Listeners\SchoolEnrollmentClosedListener;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\StateMachine\StateMachinePort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\ParentLink;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Platform\Domain\Models\DomainEventOutbox;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

afterEach(function (): void {
    foreach ([SettingsPort::class, StudentAgeReader::class, ClubLeadership::class] as $abstract) {
        app()->forgetInstance($abstract);
    }
});

it('activates a parent request only through the named membership edge and emits enrollment routing event', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(true);
    $settings->shouldReceive('resolve')->with('clubs.student_self_enroll', [])->andReturn(false);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->with($student->id)->andReturn(true);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(StudentAgeReader::class, $age);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);
        expect(fn () => app(StateMachinePort::class)->fire(edge: 'club.activate', subjectType: 'club', subjectId: $membershipId, actorId: $leader->id))->toThrow(LogicException::class);
        $service->activate(membershipId: $membershipId, actorId: $leader->id);

        expect(ClubMember::query()->findOrFail($membershipId)->status->value)->toBe('active');
        expect(DomainEventOutbox::query()->where('name', 'clubs.membership.changed')->count())->toBe(2);
    });
});

it('closes only school memberships when a school enrollment is closed', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();
    $otherSchool = School::factory()->create();
    $student = User::factory()->create();
    $schoolClub = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $otherSchoolClub = $tenant->runFor(new TenantKey('school', $otherSchool->id), fn (): Club => Club::factory()->create(['school_id' => $otherSchool->id]));
    $externalClub = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $schoolMember = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $schoolClub->id, 'student_id' => $student->id, 'school_id' => $school->id, 'created_by' => $student->id, 'status' => 'active']));
    $otherSchoolMember = $tenant->runFor(new TenantKey('school', $otherSchool->id), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $otherSchoolClub->id, 'student_id' => $student->id, 'school_id' => $otherSchool->id, 'created_by' => $student->id, 'status' => 'active']));
    $externalMember = $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $externalClub->id, 'student_id' => $student->id, 'school_id' => null, 'created_by' => $student->id, 'status' => 'active']));
    $event = new EventEnvelopeData(eventId: (string) Str::uuid7(), name: 'contingent.school_enrollment.closed', schemaVersion: 1, occurredAt: new DateTimeImmutable, schoolId: $school->id, actor: ['type' => 'system', 'id' => null], payload: ['student_id' => $student->id]);

    $tenant->runFor(new TenantKey('school', $school->id), fn () => app(SchoolEnrollmentClosedListener::class)->handle($event));
    $tenant->runFor(new TenantKey('school', $school->id), fn () => app(SchoolEnrollmentClosedListener::class)->handle($event));

    $closed = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::query()->findOrFail($schoolMember->id));
    expect($closed->status->value)->toBe('left');
    expect($closed->reason)->toBe('закрыто процессом contingent.school_enrollment.closed');
    expect($tenant->runFor(new TenantKey('school', $otherSchool->id), fn () => ClubMember::query()->findOrFail($otherSchoolMember->id)->status->value))->toBe('active');
    expect($tenant->runFor(TenantKey::platform(), fn () => ClubMember::query()->findOrFail($externalMember->id)->status->value))->toBe('active');
});

it('keeps a request pending when capacity has been exhausted', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['capacity' => 1]));
    $activeStudent = User::factory()->create();
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $activeStudent->id, 'school_id' => null, 'created_by' => $activeStudent->id, 'status' => 'active']));

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(false);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->zeroOrMoreTimes()->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);

        expect(fn () => $service->activate(membershipId: $membershipId, actorId: $leader->id))->toThrow(LogicException::class);
        expect(ClubMember::query()->findOrFail($membershipId)->status->value)->toBe('pending');
    });
});

it('requires and records parent approval for a minor self-enrollment', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.student_self_enroll', [])->andReturn(true);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->twice()->andReturn(true);
    $age = Mockery::mock(StudentAgeReader::class);
    $age->shouldReceive('isMinor')->with($student->id)->twice()->andReturn(true);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->once()->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(StudentAgeReader::class, $age);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $student->id);

        expect(fn () => $service->activate(membershipId: $membershipId, actorId: $leader->id))->toThrow(LogicException::class);
        $service->recordParentApproval(membershipId: $membershipId, parentId: $parent->id);
        $service->activate(membershipId: $membershipId, actorId: $leader->id);

        $member = ClubMember::query()->findOrFail($membershipId);
        expect($member->status->value)->toBe('active');
        expect($member->parent_approved_by)->toBe($parent->id);
        expect($member->parent_approved_at)->not->toBeNull();
    });
});

it('creates a new membership after a terminal withdrawal', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $student = User::factory()->create();
    $parent = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent): void {
        $service = app(ClubMembershipService::class);
        $first = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);
        $service->withdraw(membershipId: $first, actorId: $parent->id);
        $second = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);

        expect($second)->not->toBe($first);
        expect(ClubMember::query()->findOrFail($first)->status->value)->toBe('left');
        expect(ClubMember::query()->findOrFail($second)->status->value)->toBe('pending');
    });
});

it('rejects activation when the club is closed', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['is_active' => false]));
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(false);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        expect(fn () => $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id))
            ->toThrow(LogicException::class);
        $membership = ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $student->id,
            'school_id' => null,
            'created_by' => $parent->id,
            'status' => 'pending',
        ]);
        expect(fn () => $service->activate(membershipId: $membership->id, actorId: $leader->id))
            ->toThrow(LogicException::class);
        expect($membership->fresh()->status->value)->toBe('pending');
    });
});

it('allows a pending retry after capacity frees when an active member leaves', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['capacity' => 1]));
    $holder = User::factory()->create();
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(false);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $holder, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $activeId = ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $holder->id,
            'school_id' => null,
            'created_by' => $holder->id,
            'status' => 'active',
        ])->id;
        $pendingId = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);
        expect(fn () => $service->activate(membershipId: $pendingId, actorId: $leader->id))->toThrow(LogicException::class);
        $service->leave(membershipId: $activeId, actorId: $holder->id);
        $service->activate(membershipId: $pendingId, actorId: $leader->id);
        expect(ClubMember::query()->findOrFail($pendingId)->status->value)->toBe('active');
        expect(ClubMember::query()->where('club_id', $club->id)->where('status', 'active')->count())->toBe(1);
    });
});

it('rejects a second activate on an already active membership without duplicating enrollment', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create());
    $student = User::factory()->create();
    $parent = User::factory()->create();
    $leader = User::factory()->create();
    ParentLink::query()->create(['parent_id' => $parent->id, 'student_id' => $student->id]);

    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('clubs.enrollment_parent_approval', [])->andReturn(false);
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->with($leader->id, $club->id)->andReturn(true);
    app()->instance(SettingsPort::class, $settings);
    app()->instance(ClubLeadership::class, $leadership);

    $tenant->runFor(TenantKey::platform(), function () use ($club, $student, $parent, $leader): void {
        $service = app(ClubMembershipService::class);
        $membershipId = $service->request(clubId: $club->id, studentId: $student->id, createdBy: $parent->id);
        $service->activate(membershipId: $membershipId, actorId: $leader->id);
        expect(fn () => $service->activate(membershipId: $membershipId, actorId: $leader->id))->toThrow(LogicException::class);
        expect(ClubMember::query()->where('club_id', $club->id)->where('student_id', $student->id)->where('status', 'active')->count())->toBe(1);
    });
});
