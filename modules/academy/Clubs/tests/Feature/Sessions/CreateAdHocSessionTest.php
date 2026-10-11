<?php

declare(strict_types=1);

use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Application\Ports\School\StudentLessonData;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\StudentLessonReadResult;
use Clubs\Application\Ports\School\StudentLessonReadState;
use Clubs\Application\Sessions\CreateAdHocSession;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

it('creates a leader-authorized ad hoc session outside the schedule with its overlap warning', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $student = User::factory()->create();
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id,
        'student_id' => $student->id,
        'school_id' => null,
        'status' => 'active',
        'joined_at' => '2026-09-01T00:00:00+03:00',
        'created_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();
    $settings = Mockery::mock(SettingsPort::class);
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldNotReceive('forInterval');
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));
    $result = $tenant->runFor(TenantKey::platform(), fn (): array => (new CreateAdHocSession(
        tenant: $tenant,
        leadership: $leadership,
        overlaps: new LessonOverlapCheck($settings, $reader, $audit),
        schools: Mockery::mock(SchoolReader::class),
    ))->create(
        clubId: $club->id,
        actorId: $actor->id,
        date: '2026-09-08',
        startsAt: '15:00:00',
        endsAt: '16:00:00',
    ));

    expect($result['warnings'])->toBe(['not_applicable:external_club'])
        ->and($tenant->runFor(TenantKey::platform(), fn (): ?ClubSession => ClubSession::query()->find($result['session_id']))->schedule_id)->toBeNull();
});

it('does not insert an ad hoc session when enforce finds a lesson overlap', function (): void {
    $tenant = app(TenantContext::class);
    $school = School::factory()->create(['timezone' => 'Europe/Volgograd']);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $tenant): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $actor = User::factory()->create();
        $student = User::factory()->create();
        ClubMember::factory()->create([
            'club_id' => $club->id,
            'student_id' => $student->id,
            'school_id' => $school->id,
            'status' => 'active',
            'joined_at' => '2026-09-01T00:00:00+03:00',
            'created_by' => $actor->id,
        ]);
        $leadership = Mockery::mock(ClubLeadership::class);
        $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();
        $settings = Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->with('clubs.lesson_overlap_check_mode', ['school' => $school->id])->andReturn('enforce');
        $reader = Mockery::mock(StudentLessonReader::class);
        $reader->shouldReceive('forInterval')->once()->andReturn([$student->id => new StudentLessonReadResult(
            studentId: $student->id,
            schoolId: $school->id,
            startsAt: new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
            endsAt: new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
            state: StudentLessonReadState::Complete,
            lessons: [new StudentLessonData(
                classSubjectId: '00000000-0000-4000-8000-000000000001',
                sessionId: null,
                startsAt: new DateTimeImmutable('2026-09-08T15:30:00+03:00'),
                endsAt: new DateTimeImmutable('2026-09-08T16:30:00+03:00'),
            )],
            reason: null,
        )]);
        $audit = Mockery::mock(AuditPort::class);
        $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));
        $schools = Mockery::mock(SchoolReader::class);
        $schools->shouldReceive('get')->once()->with($school->id)->andReturn(new SchoolData(id: $school->id, timezone: 'Europe/Volgograd', isActive: true));
        $writer = new CreateAdHocSession(
            tenant: $tenant,
            leadership: $leadership,
            overlaps: new LessonOverlapCheck($settings, $reader, $audit),
            schools: $schools,
        );

        expect(fn (): array => $writer->create(
            clubId: $club->id,
            actorId: $actor->id,
            date: '2026-09-08',
            startsAt: '15:00:00',
            endsAt: '16:00:00',
        ))->toThrow(LogicException::class, 'проверкой пересечения');
        expect(ClubSession::query()->count())->toBe(0);
    });
});
