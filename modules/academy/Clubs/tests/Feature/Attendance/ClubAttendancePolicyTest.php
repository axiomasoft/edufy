<?php

declare(strict_types=1);

use Clubs\Application\Ports\Identity\SchoolMembershipData;
use Clubs\Application\Ports\Identity\SchoolMembershipReader;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSession;
use Clubs\Policies\ClubAttendancePolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

function clubAttendancePolicy(TenantContext $tenant, ClubLeadership $leadership, ?SchoolMembershipReader $memberships = null): ClubAttendancePolicy
{
    return new ClubAttendancePolicy(
        $tenant,
        $leadership,
        $memberships ?? Mockery::mock(SchoolMembershipReader::class),
        app(SchoolReader::class),
    );
}

afterEach(function (): void {
    Mockery::close();
});

it('permits a club leader to mark only an active member on the session date', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => null, 'date' => '2026-09-08']));
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => null, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $actor->id]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();
    $memberships = Mockery::mock(SchoolMembershipReader::class);

    $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership, $memberships)->authorize($actor->id, $session, $student->id));

    expect(true)->toBeTrue();
});

it('rejects attendance for a student who was not an active member', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => null, 'date' => '2026-09-08']));
    $actor = User::factory()->create();
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldNotReceive('canLead');

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, User::factory()->create()->id)))
        ->toThrow(LogicException::class, 'интервал занятия');
});

it('rejects a platform context for a school session before leader authorization', function (): void {
    $actualTenant = app(TenantContext::class);
    $school = School::factory()->create();

    $actualTenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $actor = User::factory()->create();
        $session = ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08']);
        ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $actor->id]);
        $context = Mockery::mock(TenantContext::class);
        $context->shouldReceive('isPlatform')->once()->andReturnTrue();
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldNotReceive('canLead');

        expect(fn (): null => clubAttendancePolicy($context, $leadership)->authorize($actor->id, $session, $student->id))
            ->toThrow(LogicException::class, 'совпадающий школьный контекст');
    });
});

it('enforces one attendance fact per club session and student in the database', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => null]));
    $attributes = ['session_id' => $session->id, 'school_id' => null, 'student_id' => $student->id, 'marked_by' => $actor->id, 'status' => 'present'];

    $tenant->runFor(TenantKey::platform(), fn (): ClubAttendance => ClubAttendance::factory()->create($attributes));

    expect(fn (): ClubAttendance => $tenant->runFor(TenantKey::platform(), fn (): ClubAttendance => ClubAttendance::factory()->create($attributes)))->toThrow(QueryException::class);
});

it('permits a school admin of the same school without club leadership', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $admin = User::factory()->create();
        $session = ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08']);
        ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $admin->id]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($admin->id, $club->id)->andReturnFalse();
        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->once()->with($admin->id, $school->id)->andReturn(new SchoolMembershipData(student: false, parent: false, positions: ['admin'], homeroomClassIds: []));

        clubAttendancePolicy($tenant, $leadership, $memberships)->authorize($admin->id, $session, $student->id);

        expect(true)->toBeTrue();
    });
});

it('permits a school director of the same school without club leadership', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $director = User::factory()->create();
        $session = ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08']);
        ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $director->id]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($director->id, $club->id)->andReturnFalse();
        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->once()->with($director->id, $school->id)->andReturn(new SchoolMembershipData(student: false, parent: false, positions: ['director'], homeroomClassIds: []));

        clubAttendancePolicy($tenant, $leadership, $memberships)->authorize($director->id, $session, $student->id);

        expect(true)->toBeTrue();
    });
});

it('rejects a school admin from another school', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $foreignAdmin = User::factory()->create();
        $session = ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08']);
        ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $foreignAdmin->id]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($foreignAdmin->id, $club->id)->andReturnFalse();
        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->once()->with($foreignAdmin->id, $school->id)->andReturn(new SchoolMembershipData(student: false, parent: false, positions: [], homeroomClassIds: []));

        expect(fn (): null => clubAttendancePolicy($tenant, $leadership, $memberships)->authorize($foreignAdmin->id, $session, $student->id))
            ->toThrow(LogicException::class, 'администратору своей школы');
    });
});

it('rejects a teacher who is not a club leader for a school session', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $teacher = User::factory()->create();
        $session = ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08']);
        ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active', 'joined_at' => '2026-09-01T00:00:00+03:00', 'left_at' => null, 'created_by' => $teacher->id]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($teacher->id, $club->id)->andReturnFalse();
        $memberships = Mockery::mock(SchoolMembershipReader::class);
        $memberships->shouldReceive('inSchool')->once()->with($teacher->id, $school->id)->andReturn(new SchoolMembershipData(student: false, parent: false, positions: ['teacher'], homeroomClassIds: []));

        expect(fn (): null => clubAttendancePolicy($tenant, $leadership, $memberships)->authorize($teacher->id, $session, $student->id))
            ->toThrow(LogicException::class, 'администратору своей школы');
    });
});

it('permits attendance when the student joined earlier on the session calendar day', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'date' => '2026-09-08',
        'starts_at' => '17:00:00',
        'ends_at' => '18:00:00',
    ]));
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'student_id' => $student->id,
        'school_id' => null,
        'status' => 'active',
        'joined_at' => '2026-09-08T10:00:00+03:00',
        'left_at' => null,
        'created_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

    $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id));

    expect(true)->toBeTrue();
});

it('permits attendance for a student who left the club after the session interval', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'date' => '2026-09-08',
        'starts_at' => '17:00:00',
        'ends_at' => '18:00:00',
    ]));
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'student_id' => $student->id,
        'school_id' => null,
        'status' => 'left',
        'joined_at' => '2026-09-01T00:00:00+03:00',
        'left_at' => '2026-09-08T19:00:00+03:00',
        'created_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

    $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id));

    expect(true)->toBeTrue();
});

it('rejects attendance when the student joined after the session interval ended', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'date' => '2026-09-08',
        'starts_at' => '17:00:00',
        'ends_at' => '18:00:00',
    ]));
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'student_id' => $student->id,
        'school_id' => null,
        'status' => 'active',
        'joined_at' => '2026-09-08T19:00:00+03:00',
        'left_at' => null,
        'created_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldNotReceive('canLead');

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id)))
        ->toThrow(LogicException::class, 'интервал занятия');
});

it('rejects attendance for a student who belongs to another club only', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $otherClub = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'date' => '2026-09-08',
        'starts_at' => '15:00:00',
        'ends_at' => '16:00:00',
    ]));
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $otherClub->id,
        'student_id' => $student->id,
        'school_id' => null,
        'status' => 'active',
        'joined_at' => '2026-09-01T00:00:00+03:00',
        'left_at' => null,
        'created_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldNotReceive('canLead');

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id)))
        ->toThrow(LogicException::class, 'интервал занятия');
});

it('rejects school attendance when membership starts after the session interval in the school timezone', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create(['timezone' => 'Europe/Moscow']);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $actor = User::factory()->create();
        $session = ClubSession::factory()->create([
            'club_id' => $club->id,
            'school_id' => $school->id,
            'date' => '2026-09-08',
            'starts_at' => '17:00:00',
            'ends_at' => '18:00:00',
        ]);
        ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => 'active',
            'joined_at' => '2026-09-08T18:30:00+03:00',
            'left_at' => null,
            'created_by' => $actor->id,
        ]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldNotReceive('canLead');

        expect(fn (): null => clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id))
            ->toThrow(LogicException::class, 'интервал занятия');
    });
});

it('permits school attendance when membership begins at session start in the school timezone', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create(['timezone' => 'Europe/Moscow']);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = User::factory()->create();
        $actor = User::factory()->create();
        $session = ClubSession::factory()->create([
            'club_id' => $club->id,
            'school_id' => $school->id,
            'date' => '2026-09-08',
            'starts_at' => '17:00:00',
            'ends_at' => '18:00:00',
        ]);
        ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => 'active',
            'joined_at' => '2026-09-08T14:00:00+00:00',
            'left_at' => null,
            'created_by' => $actor->id,
        ]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

        clubAttendancePolicy($tenant, $leadership)->authorize($actor->id, $session, $student->id);

        expect(true)->toBeTrue();
    });
});

it('never permits an attendance fact without a human marker', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create(['club_id' => $club->id, 'school_id' => null]));
    $student = User::factory()->create();

    expect(fn (): ClubAttendance => $tenant->runFor(TenantKey::platform(), fn (): ClubAttendance => ClubAttendance::factory()->create(['session_id' => $session->id, 'school_id' => null, 'student_id' => $student->id, 'marked_by' => null, 'status' => 'present'])))->toThrow(QueryException::class);
});
