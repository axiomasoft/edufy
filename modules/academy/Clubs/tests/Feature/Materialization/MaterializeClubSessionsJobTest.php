<?php

declare(strict_types=1);

use Clubs\Application\Materialization\CalendarFilter;
use Clubs\Application\Materialization\MaterializeClubSessionsJob;
use Clubs\Application\Materialization\PlannedSessionReconciliation;
use Clubs\Application\Materialization\SessionUpsert;
use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\ScheduleCalendarDay;
use Clubs\Application\Ports\School\ScheduleSource;
use Clubs\Application\Ports\School\SchoolData;
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Schedule\OpenScheduleRow;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubAttendance;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Domain\Models\School;

uses(RefreshDatabase::class);

function clubMaterializationJob(
    TenantContext $tenant,
    SettingsPort $settings,
    ?ScheduleSource $calendarSource = null,
    int $auditWrites = 1,
    int $eventPublishes = 1,
): MaterializeClubSessionsJob {
    $calendarSource ??= Mockery::mock(ScheduleSource::class);
    $overlapAudit = Mockery::mock(AuditPort::class);
    $overlapAudit->shouldReceive('write')->times($auditWrites)->andReturn(new AuditKey(1, new DateTimeImmutable));
    $materializationAudit = Mockery::mock(AuditPort::class);
    $materializationAudit->shouldReceive('write')->times($auditWrites)->andReturn(new AuditKey(2, new DateTimeImmutable));
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->times($auditWrites)->andReturn(['payload_fields' => []]);
    $registry->shouldReceive('validate')->times($auditWrites)->andReturn([]);
    $events = Mockery::mock(EventBus::class);
    $events->shouldReceive('publish')->times($eventPublishes);

    return new MaterializeClubSessionsJob(
        $tenant,
        $settings,
        Mockery::mock(SchoolReader::class),
        new CalendarFilter($calendarSource),
        new SessionUpsert,
        new PlannedSessionReconciliation,
        new LessonOverlapCheck($settings, Mockery::mock(StudentLessonReader::class), $overlapAudit),
        $materializationAudit,
        $events,
        $registry,
    );
}

afterEach(function (): void {
    Mockery::close();
});

it('is idempotent for an external club and never applies a school calendar to it', function (): void {
    $tenant = app(TenantContext::class);
    $today = now()->toDateString();
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create(['club_id' => $club->id, 'student_id' => $student->id, 'school_id' => null, 'status' => 'active', 'joined_at' => now()->subDay(), 'created_by' => $student->id]));
    $tenant->runFor(TenantKey::platform(), fn (): ClubSchedule => ClubSchedule::factory()->create(['club_id' => $club->id, 'school_id' => null, 'weekday' => (int) now()->isoWeekday(), 'valid_from' => $today, 'valid_to' => null, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00']));
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('sch.materialization_horizon_days', [])->twice()->andReturn(1);
    $calendarSource = Mockery::mock(ScheduleSource::class);
    $calendarSource->shouldNotReceive('calendar');
    $job = clubMaterializationJob($tenant, $settings, $calendarSource, auditWrites: 2, eventPublishes: 2);

    $first = $tenant->runFor(TenantKey::platform(), fn (): array => $job->materialize($club->id, $today, $today));
    $snapshot = $tenant->runFor(TenantKey::platform(), fn (): array => ClubSession::query()->orderBy('id')->get()->map->getAttributes()->all());
    $second = $tenant->runFor(TenantKey::platform(), fn (): array => $job->materialize($club->id, $today, $today));

    expect($first['created'])->toBe(1)->and($second['unchanged'])->toBe(1)->and($tenant->runFor(TenantKey::platform(), fn (): array => ClubSession::query()->orderBy('id')->get()->map->getAttributes()->all()))->toBe($snapshot);
});

it('cancels obsolete planned sessions after schedule close and reopen at a new time', function (): void {
    $tenant = app(TenantContext::class);
    $day = now()->toDateString();
    $weekday = (int) now()->isoWeekday();
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = User::factory()->create();
    $tenant->runFor(TenantKey::platform(), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id, 'student_id' => $student->id, 'school_id' => null, 'status' => 'active',
        'joined_at' => now()->subDay(), 'created_by' => $student->id,
    ]));
    $firstRow = $tenant->runFor(TenantKey::platform(), fn (): string => app(OpenScheduleRow::class)->open($club->id, [
        'weekday' => $weekday, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'valid_from' => now()->subMonth()->toDateString(),
    ]));
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('sch.materialization_horizon_days', [])->twice()->andReturn(14);
    $calendarSource = Mockery::mock(ScheduleSource::class);
    $calendarSource->shouldNotReceive('calendar');
    $job = clubMaterializationJob($tenant, $settings, $calendarSource, auditWrites: 2, eventPublishes: 2);

    $tenant->runFor(TenantKey::platform(), fn (): array => $job->materialize($club->id, $day, $day));
    $stale = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::query()->where('starts_at', '15:00:00')->sole());
    expect($stale->status->value)->toBe('planned');

    $tenant->runFor(TenantKey::platform(), fn (): null => app(OpenScheduleRow::class)->close($firstRow, $day));
    $tenant->runFor(TenantKey::platform(), fn (): string => app(OpenScheduleRow::class)->open($club->id, [
        'weekday' => $weekday, 'starts_at' => '17:00:00', 'ends_at' => '18:00:00', 'valid_from' => $day,
    ]));
    $second = $tenant->runFor(TenantKey::platform(), fn (): array => $job->materialize($club->id, $day, $day));

    expect($second['created'])->toBe(1)
        ->and($second['cancelled'])->toBe(1)
        ->and($tenant->runFor(TenantKey::platform(), fn (): string => ClubSession::query()->findOrFail($stale->id)->status->value))->toBe('cancelled')
        ->and($tenant->runFor(TenantKey::platform(), fn (): string => ClubSession::query()->where('starts_at', '17:00:00')->sole()->status->value))->toBe('planned');
});

it('cancels planned schedule sessions on a school holiday without touching ad-hoc or held sessions', function (): void {
    $tenant = app(TenantContext::class);
    $day = now()->toDateString();
    $weekday = (int) now()->isoWeekday();
    $school = School::factory()->create();
    $club = $tenant->runFor(new TenantKey('school', $school->id), fn (): Club => Club::factory()->create(['school_id' => $school->id]));
    $student = User::factory()->create();
    $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id, 'status' => 'active',
        'joined_at' => now()->subDay(), 'created_by' => $student->id,
    ]));
    $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubSchedule => ClubSchedule::factory()->create([
        'club_id' => $club->id, 'school_id' => $school->id, 'weekday' => $weekday,
        'valid_from' => $day, 'valid_to' => null, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00',
    ]));
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('sch.materialization_horizon_days', ['school' => $school->id])->twice()->andReturn(14);
    $settings->shouldReceive('resolve')->with('clubs.follow_school_calendar', ['school' => $school->id])->once()->andReturn(false);
    $settings->shouldReceive('resolve')->with('clubs.follow_school_calendar', ['school' => $school->id])->once()->andReturn(true);
    $settings->shouldReceive('resolve')->with('clubs.lesson_overlap_check_mode', ['school' => $school->id])->once()->andReturn('off');
    $schoolReader = Mockery::mock(SchoolReader::class);
    $schoolReader->shouldReceive('get')->twice()->with($school->id)->andReturn(new SchoolData(id: $school->id, timezone: 'Europe/Moscow', isActive: true));
    $calendarSource = Mockery::mock(ScheduleSource::class);
    $calendarSource->shouldReceive('calendar')->once()->with($day)->andReturn([
        new ScheduleCalendarDay(type: 'holiday', weekday: null, grade: null, classId: null),
    ]);
    $overlapAudit = Mockery::mock(AuditPort::class);
    $overlapAudit->shouldReceive('write')->atLeast()->once()->andReturn(new AuditKey(1, new DateTimeImmutable));
    $materializationAudit = Mockery::mock(AuditPort::class);
    $materializationAudit->shouldReceive('write')->twice()->andReturn(new AuditKey(2, new DateTimeImmutable));
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->twice()->andReturn(['payload_fields' => []]);
    $registry->shouldReceive('validate')->twice()->andReturn([]);
    $events = Mockery::mock(EventBus::class);
    $events->shouldReceive('publish')->twice();
    $job = new MaterializeClubSessionsJob(
        $tenant, $settings, $schoolReader, new CalendarFilter($calendarSource), new SessionUpsert,
        new PlannedSessionReconciliation,
        new LessonOverlapCheck($settings, Mockery::mock(StudentLessonReader::class), $overlapAudit),
        $materializationAudit, $events, $registry,
    );

    $tenant->runFor(new TenantKey('school', $school->id), fn (): array => $job->materialize($club->id, $day, $day));
    $materialized = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubSession => ClubSession::query()->whereNotNull('schedule_id')->sole());
    $adhoc = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubSession => ClubSession::query()->create([
        'club_id' => $club->id, 'school_id' => $school->id, 'schedule_id' => null,
        'date' => $day, 'starts_at' => '10:00:00', 'ends_at' => '11:00:00', 'status' => 'planned',
    ]));
    $held = $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubSession => ClubSession::query()->create([
        'club_id' => $club->id, 'school_id' => $school->id, 'schedule_id' => null,
        'date' => $day, 'starts_at' => '12:00:00', 'ends_at' => '13:00:00', 'status' => 'held', 'topic' => 'Сохранить',
    ]));
    $tenant->runFor(new TenantKey('school', $school->id), fn (): ClubAttendance => ClubAttendance::factory()->create([
        'session_id' => $materialized->id, 'school_id' => $school->id, 'student_id' => $student->id,
        'marked_by' => $student->id, 'status' => 'present',
    ]));

    $second = $tenant->runFor(new TenantKey('school', $school->id), fn (): array => $job->materialize($club->id, $day, $day));

    expect($second['cancelled'])->toBe(1)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): string => $materialized->fresh()->status->value))->toBe('cancelled')
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): int => ClubAttendance::query()->where('session_id', $materialized->id)->count()))->toBe(1)
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): string => $adhoc->fresh()->status->value))->toBe('planned')
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): string => $held->fresh()->status->value))->toBe('held')
        ->and($tenant->runFor(new TenantKey('school', $school->id), fn (): ?string => $held->fresh()->topic))->toBe('Сохранить');
});
