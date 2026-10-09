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
use Clubs\Application\Ports\School\SchoolReader;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Sessions\HoldSession;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSchedule;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Identity\Database\Factories\UserRecords;
use Mockery\MockInterface;

require_once __DIR__.'/bootstrap.php';

afterEach(function (): void {
    Mockery::close();
});

it('Inv88 keeps materialization idempotent and protects held sessions', function (): void {
    $tenant = app(TenantContext::class);
    $today = now()->toDateString();
    $club = clubsInvariantRunAsPlatform(fn (): Club => Club::factory()->create(['school_id' => null]));
    $student = UserRecords::create();
    clubsInvariantRunAsPlatform(fn (): ClubMember => ClubMember::factory()->create([
        'club_id' => clubsInvariantModelKey($club),
        'student_id' => clubsInvariantModelKey($student),
        'school_id' => null,
        'status' => 'active',
        'joined_at' => now()->subDay(),
        'created_by' => clubsInvariantModelKey($student),
    ]));
    clubsInvariantRunAsPlatform(fn (): ClubSchedule => ClubSchedule::factory()->create([
        'club_id' => clubsInvariantModelKey($club),
        'school_id' => null,
        'weekday' => (int) now()->isoWeekday(),
        'valid_from' => $today,
        'valid_to' => null,
        'starts_at' => '15:00:00',
        'ends_at' => '16:00:00',
    ]));

    /** @var SettingsPort&MockInterface $settings */
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->with('sch.materialization_horizon_days', [])->twice()->andReturn(1);
    /** @var ScheduleSource&MockInterface $calendarSource */
    $calendarSource = Mockery::mock(ScheduleSource::class);
    $calendarSource->shouldNotReceive('calendar');
    /** @var AuditPort&MockInterface $overlapAudit */
    $overlapAudit = Mockery::mock(AuditPort::class);
    $overlapAudit->shouldReceive('write')->twice()->andReturn(new AuditKey(1, new DateTimeImmutable));
    /** @var AuditPort&MockInterface $materializationAudit */
    $materializationAudit = Mockery::mock(AuditPort::class);
    $materializationAudit->shouldReceive('write')->twice()->andReturn(new AuditKey(2, new DateTimeImmutable));
    /** @var EventRegistry&MockInterface $registry */
    $registry = Mockery::mock(EventRegistry::class);
    $registry->shouldReceive('definition')->twice()->andReturn(['payload_fields' => []]);
    $registry->shouldReceive('validate')->twice()->andReturn([]);
    /** @var EventBus&MockInterface $events */
    $events = Mockery::mock(EventBus::class);
    $events->shouldReceive('publish')->twice();
    /** @var SchoolReader&MockInterface $schoolReader */
    $schoolReader = Mockery::mock(SchoolReader::class);
    /** @var StudentLessonReader&MockInterface $lessonReader */
    $lessonReader = Mockery::mock(StudentLessonReader::class);
    $job = new MaterializeClubSessionsJob(
        $tenant,
        $settings,
        $schoolReader,
        new CalendarFilter($calendarSource),
        new SessionUpsert,
        new PlannedSessionReconciliation,
        new LessonOverlapCheck($settings, $lessonReader, $overlapAudit),
        $materializationAudit,
        $events,
        $registry,
    );

    $first = clubsInvariantRunAsPlatform(fn (): array => $job->materialize(clubId: clubsInvariantModelKey($club), from: $today, to: $today));
    $session = clubsInvariantRunAsPlatform(fn (): ClubSession => ClubSession::query()->sole());
    /** @var ClubLeadership&MockInterface $leadership */
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->andReturnTrue();
    clubsInvariantRunAsPlatform(fn (): null => (new HoldSession($leadership))->hold(sessionId: clubsInvariantModelKey($session), actorId: clubsInvariantModelKey($student), topic: 'Тема'));
    $second = clubsInvariantRunAsPlatform(fn (): array => $job->materialize(clubId: clubsInvariantModelKey($club), from: $today, to: $today));

    expect($first['created'])->toBe(1)
        ->and($second['protected'])->toBe(1)
        ->and(clubsInvariantRunAsPlatform(fn (): string => ClubSession::query()->sole()->status->value))->toBe('held');
});

it('Inv88 applies the school calendar only when follow_school_calendar is enabled', function (): void {
    $school = invariantClubSchool();
    $club = invariantClubInSchool($school);
    /** @var ScheduleSource&MockInterface $source */
    $source = Mockery::mock(ScheduleSource::class);
    $source->shouldReceive('calendar')->once()->with('2026-09-08')->andReturn([
        new ScheduleCalendarDay(type: 'holiday', weekday: null, grade: null, classId: null),
    ]);

    $filter = new CalendarFilter($source);
    expect($filter->skips(date: '2026-09-08', followSchoolCalendar: true))->toBeTrue()
        ->and($filter->skips(date: '2026-09-08', followSchoolCalendar: false))->toBeFalse();
});
