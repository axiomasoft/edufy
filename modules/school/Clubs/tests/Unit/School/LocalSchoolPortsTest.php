<?php

declare(strict_types=1);

use Clubs\Application\Ports\School as Ports;
use Clubs\Application\Ports\School\SchoolMembershipReader;
use Clubs\Application\Ports\School\SchoolPermissionReader;
use Clubs\Infrastructure\School as Local;
use Contingent\Contracts as Contingent;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Journal\Contracts as Journal;
use SchoolOrg\Contracts as SchoolOrg;

uses(ServiceTestCase::class);

const LOCAL_CLUBS_SCHOOL = '01920000-0000-7000-8000-0000000009a1';
const LOCAL_CLUBS_OTHER_SCHOOL = '01920000-0000-7000-8000-0000000009a2';

beforeEach(function (): void {
    Http::fake();
    Http::preventStrayRequests();
    $this->sql = [];
    DB::connection()->beforeExecuting(function (string $query): never {
        $this->sql[] = $query;
        throw new RuntimeException('Local adapter attempted SQL instead of delegating to its owner contract.');
    });
});

afterEach(function (): void {
    Http::assertNothingSent();
    expect($this->sql)->toBe([]);
});

/** Resolve the real Clubs binding with an explicit public owner-contract fake. */
function clubsLocalPort(string $port, string $owner, object $fake): object
{
    app()->instance($owner, $fake);

    return app($port);
}

it('delegates school permission inputs and preserves the ambient tenant and owner denials', function (?string $schoolId): void {
    $tenant = app(TenantContext::class);
    $key = $schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId);
    $owner = Mockery::mock(SchoolOrg\SchoolPermissionReader::class);
    $owner->shouldReceive('roleFor')->once()->with('actor-granted', 'app.clubs.vetting.review')
        ->andReturnUsing(function () use ($tenant, $key): string {
            expect($tenant->key())->toEqual($key);

            return 'director';
        });
    $owner->shouldReceive('roleFor')->once()->with('actor-denied', 'app.clubs.vetting.review')->andReturnNull();
    $owner->shouldReceive('roleFor')->once()->with('actor-denied', ' clubs.vetting.review ')->andReturnNull();
    $owner->shouldReceive('actorIdsFor')->once()->with('app.clubs.vetting.review')->andReturn(['second', 'first']);
    $reader = clubsLocalPort(SchoolPermissionReader::class, SchoolOrg\SchoolPermissionReader::class, $owner);

    $tenant->runFor($key, function () use ($reader, $tenant, $key): void {
        expect($reader)->toBeInstanceOf(Local\LocalSchoolPermissionReader::class)
            ->and($reader->roleFor('actor-granted', 'app.clubs.vetting.review'))->toBe('director')
            ->and($reader->roleFor('actor-denied', 'app.clubs.vetting.review'))->toBeNull()
            ->and($reader->roleFor('actor-denied', ' clubs.vetting.review '))->toBeNull()
            ->and($reader->actorIdsFor('app.clubs.vetting.review'))->toBe(['second', 'first'])
            ->and($tenant->key())->toEqual($key);
    });
})->with([LOCAL_CLUBS_SCHOOL, LOCAL_CLUBS_OTHER_SCHOOL, null]);

it('maps membership facts and delegates all membership queries without changing actor or school', function (): void {
    $owner = Mockery::mock(Contingent\SchoolMembershipReader::class);
    $owner->shouldReceive('schoolIds')->once()->with('actor')->andReturn([LOCAL_CLUBS_OTHER_SCHOOL, LOCAL_CLUBS_SCHOOL]);
    $owner->shouldReceive('inSchool')->once()->with('actor', LOCAL_CLUBS_SCHOOL)
        ->andReturn(new Contingent\SchoolMembershipData(true, false, ['teacher', 'director'], ['class-b', 'class-a']));
    $owner->shouldReceive('inSchool')->once()->with('outsider', LOCAL_CLUBS_OTHER_SCHOOL)
        ->andReturn(new Contingent\SchoolMembershipData(false, false, [], []));
    $owner->shouldReceive('activeStaffUserIds')->once()->withNoArgs()->andReturn(['staff-b', 'staff-a']);
    $owner->shouldReceive('adminDirectorStaffUserIds')->once()->withNoArgs()->andReturn(['director']);
    $reader = clubsLocalPort(SchoolMembershipReader::class, Contingent\SchoolMembershipReader::class, $owner);

    expect($reader)->toBeInstanceOf(Local\LocalSchoolMembershipReader::class)
        ->and($reader->schoolIds('actor'))->toBe([LOCAL_CLUBS_OTHER_SCHOOL, LOCAL_CLUBS_SCHOOL]);
    $facts = $reader->inSchool('actor', LOCAL_CLUBS_SCHOOL);
    expect([$facts->student, $facts->parent, $facts->positions, $facts->homeroomClassIds])
        ->toBe([true, false, ['teacher', 'director'], ['class-b', 'class-a']])
        ->and($reader->inSchool('outsider', LOCAL_CLUBS_OTHER_SCHOOL)->hasMembership())->toBeFalse()
        ->and($reader->activeStaffUserIds())->toBe(['staff-b', 'staff-a'])
        ->and($reader->adminDirectorStaffUserIds())->toBe(['director']);
});

it('delegates the exact participant school and cursor and maps owner pages without changing the tenant', function (string $schoolId, ?string $cursor, array $ids, ?string $next): void {
    $tenant = app(TenantContext::class);
    $key = new TenantKey('school', LOCAL_CLUBS_SCHOOL);
    $owner = Mockery::mock(Contingent\SchoolParticipantsReader::class);
    $owner->shouldReceive('page')->once()->with($schoolId, $cursor)
        ->andReturnUsing(function () use ($tenant, $key, $ids, $next): array {
            expect($tenant->key())->toEqual($key);

            return ['participant_ids' => $ids, 'next_cursor' => $next];
        });
    $reader = clubsLocalPort(Ports\SchoolParticipants::class, Contingent\SchoolParticipantsReader::class, $owner);

    $tenant->runFor($key, function () use ($reader, $schoolId, $cursor, $ids, $next, $tenant, $key): void {
        expect($reader)->toBeInstanceOf(Local\LocalSchoolParticipants::class)
            ->and($reader->page($schoolId, $cursor))->toBe(['ids' => $ids, 'next' => $next])
            ->and($tenant->key())->toEqual($key);
    });
})->with([
    'full first page' => [LOCAL_CLUBS_SCHOOL, null, array_map(fn (int $id): string => sprintf('participant-%03d', $id), range(1, 100)), 'participant-100'],
    'short final page' => [LOCAL_CLUBS_SCHOOL, 'participant-100', ['participant-101', 'participant-102'], null],
    'empty cursor in another school' => [LOCAL_CLUBS_OTHER_SCHOOL, '', [], null],
    'no further participants' => [LOCAL_CLUBS_OTHER_SCHOOL, 'participant-102', [], null],
]);

it('preserves approved verification facts and an owner refusal', function (bool $approved): void {
    $owner = Mockery::mock(Contingent\ApprovedStaffVerificationReader::class);
    $owner->shouldReceive('forUserInSchool')->once()->with('actor', LOCAL_CLUBS_SCHOOL)
        ->andReturn($approved ? new Contingent\ApprovedStaffVerificationData('verification', 'actor', LOCAL_CLUBS_SCHOOL) : null);
    $reader = clubsLocalPort(Ports\ApprovedStaffVerificationReader::class, Contingent\ApprovedStaffVerificationReader::class, $owner);
    $data = $reader->forUserInSchool('actor', LOCAL_CLUBS_SCHOOL);

    expect($reader)->toBeInstanceOf(Local\LocalApprovedStaffVerificationReader::class);
    expect($data === null ? null : [$data->verificationId, $data->userId, $data->schoolId])
        ->toBe($approved ? ['verification', 'actor', LOCAL_CLUBS_SCHOOL] : null);
})->with([true, false]);

it('preserves the complete prescreen payload and owner verdict', function (array $verdict): void {
    $verification = ['id' => 'verification', 'actor_id' => 'actor', 'school_id' => LOCAL_CLUBS_SCHOOL,
        'reason' => 'review', 'attachments' => [['id' => 'opaque-file']], 'content' => 'exact text'];
    $owner = Mockery::mock(Contingent\PrescreenPort::class);
    $owner->shouldReceive('start')->once()->with($verification)->andReturn($verdict);
    $port = clubsLocalPort(Ports\PrescreenPort::class, Contingent\PrescreenPort::class, $owner);

    expect($port)->toBeInstanceOf(Local\LocalPrescreenPort::class)
        ->and($port->start($verification))->toBe($verdict);
})->with([
    'allow' => [['verdict' => 'allow', 'request_id' => 'request', 'content_out' => 'unchanged']],
    'hold' => [['verdict' => 'hold', 'case_id' => 'case', 'reasons' => ['review']]],
    'reject' => [['verdict' => 'reject', 'reasons' => ['owner-refusal']]],
    'unconfigured' => [['unconfigured' => true]],
]);

it('preserves independent sanction decisions in the ambient school or platform scope', function (bool $fastTrackAllowed, bool $teachingAllowed, ?string $schoolId): void {
    $tenant = app(TenantContext::class);
    $key = $schoolId === null ? TenantKey::platform() : new TenantKey('school', $schoolId);
    $gate = Mockery::mock(Contingent\SanctionGate::class);
    $gate->shouldReceive('permitsFastTrack')->once()->with('actor')->andReturnUsing(function () use ($tenant, $key, $fastTrackAllowed): bool {
        expect($tenant->key())->toEqual($key);

        return $fastTrackAllowed;
    });
    $reader = Mockery::mock(Contingent\TeachingSanctionReader::class);
    $reader->shouldReceive('hasNoActiveTeachingSanction')->once()->with('actor')->andReturnUsing(function () use ($tenant, $key, $teachingAllowed): bool {
        expect($tenant->key())->toEqual($key);

        return $teachingAllowed;
    });

    $localGate = clubsLocalPort(Ports\SanctionGate::class, Contingent\SanctionGate::class, $gate);
    $localReader = clubsLocalPort(Ports\TeachingSanctionReader::class, Contingent\TeachingSanctionReader::class, $reader);
    $tenant->runFor($key, function () use ($localGate, $localReader, $fastTrackAllowed, $teachingAllowed, $tenant, $key): void {
        expect($localGate)->toBeInstanceOf(Local\LocalSanctionGate::class)
            ->and($localGate->permitsFastTrack('actor'))->toBe($fastTrackAllowed)
            ->and($localReader)->toBeInstanceOf(Local\LocalTeachingSanctionReader::class)
            ->and($localReader->hasNoActiveTeachingSanction('actor'))->toBe($teachingAllowed)
            ->and($tenant->key())->toEqual($key);
    });
})->with([[true, true], [true, false], [false, true], [false, false]])
    ->with([LOCAL_CLUBS_SCHOOL, LOCAL_CLUBS_OTHER_SCHOOL, null]);

it('maps all school facts and preserves a missing school', function (bool $found): void {
    $owner = Mockery::mock(SchoolOrg\SchoolReader::class);
    $owner->shouldReceive('get')->once()->with(LOCAL_CLUBS_SCHOOL)
        ->andReturn($found ? new SchoolOrg\SchoolData(LOCAL_CLUBS_SCHOOL, 'Europe/Astrakhan', false, 'country', 'region') : null);
    $reader = clubsLocalPort(Ports\SchoolReader::class, SchoolOrg\SchoolReader::class, $owner);
    $data = $reader->get(LOCAL_CLUBS_SCHOOL);

    expect($reader)->toBeInstanceOf(Local\LocalSchoolReader::class)
        ->and($data === null ? null : [$data->id, $data->timezone, $data->isActive, $data->countryId, $data->regionId])
        ->toBe($found ? [LOCAL_CLUBS_SCHOOL, 'Europe/Astrakhan', false, 'country', 'region'] : null);
})->with([true, false]);

it('delegates all schedule inputs and maps nullable audience and calendar facts in the current tenant', function (): void {
    $tenant = app(TenantContext::class);
    $key = new TenantKey('school', LOCAL_CLUBS_SCHOOL);
    $ownerAudience = new SchoolOrg\ScheduleAudience('subject', null, 'group', 'teacher', 'year', 5, false, 'calendar-class');
    $audience = new Ports\ScheduleAudience('subject', null, 'group', 'teacher', 'year', 5, false, 'calendar-class');
    $owner = Mockery::mock(SchoolOrg\ScheduleSource::class);
    $owner->shouldReceive('activeSchoolIds')->once()->with('after-school', 17)->andReturn([LOCAL_CLUBS_OTHER_SCHOOL]);
    $owner->shouldReceive('audiences')->once()->with(['subject', 'subject'])->andReturnUsing(function () use ($tenant, $key, $ownerAudience): array {
        expect($tenant->key())->toEqual($key);

        return ['subject' => $ownerAudience];
    });
    $owner->shouldReceive('calendar')->once()->with('2026-10-21')->andReturn([new SchoolOrg\ScheduleCalendarDay('holiday', null, 5, 'calendar-class')]);
    $owner->shouldReceive('assertRooms')->once()->with(['room-b', 'room-a', 'room-b'])->andReturnNull();
    $owner->shouldReceive('termStartsOn')->once()->with(Mockery::on(fn ($a): bool => $a == $ownerAudience), '2026-10-21')->andReturn('2026-09-01');
    $source = clubsLocalPort(Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, $owner);

    expect($source)->toBeInstanceOf(Local\LocalScheduleSource::class)
        ->and($source->activeSchoolIds('after-school', 17))->toBe([LOCAL_CLUBS_OTHER_SCHOOL]);
    $tenant->runFor($key, function () use ($source, $audience, $tenant, $key): void {
        expect($source->audiences(['subject', 'subject']))->toEqual(['subject' => $audience])
            ->and($source->calendar('2026-10-21'))->toEqual([new Ports\ScheduleCalendarDay('holiday', null, 5, 'calendar-class')]);
        $source->assertRooms(['room-b', 'room-a', 'room-b']);
        expect($source->termStartsOn($audience, '2026-10-21'))->toBe('2026-09-01')
            ->and($tenant->key())->toEqual($key);
    });
});

it('maps lesson states and exact dates while keeping unanswered students unavailable', function (): void {
    $from = new DateTimeImmutable('2026-10-21T12:00:00+04:00');
    $to = new DateTimeImmutable('2026-10-21T13:00:00+04:00');
    $owner = Mockery::mock(Journal\StudentLessonReader::class);
    $owner->shouldReceive('forInterval')->once()->with(LOCAL_CLUBS_SCHOOL, ['a', 'b', 'c', 'missing', 'a'], $from, $to)->andReturn([
        'a' => new Journal\StudentLessonReadResult('a', LOCAL_CLUBS_SCHOOL, $from, $to, Journal\StudentLessonReadState::Complete,
            [new Journal\StudentLessonData('subject', null, $from, $to)], null),
        'b' => new Journal\StudentLessonReadResult('b', LOCAL_CLUBS_SCHOOL, $from, $to, Journal\StudentLessonReadState::NotApplicable, [], 'not_enrolled'),
        'c' => new Journal\StudentLessonReadResult('c', LOCAL_CLUBS_SCHOOL, $from, $to, Journal\StudentLessonReadState::Unavailable, [], 'incomplete_schedule'),
    ]);
    $reader = clubsLocalPort(Ports\StudentLessonReader::class, Journal\StudentLessonReader::class, $owner);
    $results = $reader->forInterval(LOCAL_CLUBS_SCHOOL, ['a', 'b', 'c', 'missing', 'a'], $from, $to);

    expect($reader)->toBeInstanceOf(Local\LocalStudentLessonReader::class)
        ->and(array_keys($results))->toBe(['a', 'b', 'c', 'missing'])
        ->and($results['a']->state)->toBe(Ports\StudentLessonReadState::Complete)
        ->and($results['a']->reason)->toBeNull()
        ->and($results['a']->lessons)->toEqual([new Ports\StudentLessonData('subject', null, $from, $to)])
        ->and($results['b']->state)->toBe(Ports\StudentLessonReadState::NotApplicable)->and($results['b']->reason)->toBe('not_enrolled')
        ->and($results['c']->state)->toBe(Ports\StudentLessonReadState::Unavailable)->and($results['c']->reason)->toBe('incomplete_schedule')
        ->and($results['missing']->state)->toBe(Ports\StudentLessonReadState::Unavailable)->and($results['missing']->reason)->toBe('not_answered');
    foreach ($results as $id => $result) {
        expect([$result->studentId, $result->schoolId, $result->startsAt, $result->endsAt])->toBe([$id, LOCAL_CLUBS_SCHOOL, $from, $to]);
    }
});

it('projects protected overlaps in input order and treats touching intervals and nonmembers as clear', function (): void {
    $from = new DateTimeImmutable('2026-10-21T12:00:00+04:00');
    $to = new DateTimeImmutable('2026-10-21T13:00:00+04:00');
    $owner = Mockery::mock(Journal\StudentLessonReader::class);
    foreach (['overlap', 'touching', 'nonmember'] as $student) {
        $lessons = match ($student) {
            'overlap' => [new Journal\StudentLessonData('subject', 'session', $from, $to)],
            'touching' => [new Journal\StudentLessonData('subject', null, $from->modify('-1 hour'), $from),
                new Journal\StudentLessonData('subject', null, $to, $to->modify('+1 hour'))],
            default => [],
        };
        $owner->shouldReceive('forInterval')->once()->with(LOCAL_CLUBS_SCHOOL, [$student], $from, $to)->andReturn([
            $student => new Journal\StudentLessonReadResult($student, LOCAL_CLUBS_SCHOOL, $from, $to,
                $student === 'nonmember' ? Journal\StudentLessonReadState::NotApplicable : Journal\StudentLessonReadState::Complete,
                $lessons, $student === 'nonmember' ? 'not_enrolled' : null),
        ]);
    }
    $port = clubsLocalPort(Ports\SchoolIntervals::class, Journal\StudentLessonReader::class, $owner);
    $intervals = array_map(fn (string $student): array => ['student_id' => $student, 'starts_at' => $from, 'ends_at' => $to], ['overlap', 'touching', 'nonmember']);

    expect($port)->toBeInstanceOf(Local\LocalSchoolIntervals::class)
        ->and($port->overlaps(LOCAL_CLUBS_SCHOOL, []))->toBe([])
        ->and($port->overlaps(LOCAL_CLUBS_SCHOOL, $intervals))->toBe([true, false, false]);
});

it('refuses the entire overlap answer when a student is unavailable or unanswered', function (bool $answered): void {
    $from = new DateTimeImmutable('2026-10-21T12:00:00+04:00');
    $to = $from->modify('+1 hour');
    $owner = Mockery::mock(Journal\StudentLessonReader::class);
    $owner->shouldReceive('forInterval')->once()->with(LOCAL_CLUBS_SCHOOL, ['student'], $from, $to)
        ->andReturn($answered ? ['student' => new Journal\StudentLessonReadResult('student', LOCAL_CLUBS_SCHOOL, $from, $to,
            Journal\StudentLessonReadState::Unavailable, [], 'incomplete_schedule')] : []);
    $port = clubsLocalPort(Ports\SchoolIntervals::class, Journal\StudentLessonReader::class, $owner);

    expect(fn () => $port->overlaps(LOCAL_CLUBS_SCHOOL, [['student_id' => 'student', 'starts_at' => $from, 'ends_at' => $to]]))
        ->toThrow(CapabilityUnavailable::class);
})->with([true, false]);

it('propagates the exact owner error without fallback IO', function (string $port, string $ownerContract, string $method, array $arguments, string $errorKind): void {
    $error = $errorKind === 'unavailable'
        ? new CapabilityUnavailable('owner.contract', 'school', 'owner-refusal')
        : new DomainException('owner rejected this operation');
    $owner = Mockery::mock($ownerContract);
    $ownerMethod = $method;
    $ownerArguments = $arguments;
    if ($method === 'overlaps') {
        $ownerMethod = 'forInterval';
        $interval = $arguments[1][0];
        $ownerArguments = [$arguments[0], [$interval['student_id']], $interval['starts_at'], $interval['ends_at']];
    } elseif ($method === 'termStartsOn') {
        $ownerAudience = new SchoolOrg\ScheduleAudience(...get_object_vars($arguments[0]));
        $ownerArguments[0] = Mockery::on(fn ($actual): bool => $actual == $ownerAudience);
    }
    $owner->shouldReceive($ownerMethod)->once()->withArgs($ownerArguments)->andThrow($error);
    $adapter = clubsLocalPort($port, $ownerContract, $owner);
    $caught = null;
    try {
        $adapter->$method(...$arguments);
    } catch (Throwable $failure) {
        $caught = $failure;
    }

    expect($caught)->toBe($error);
})->with([
    'verification' => [Ports\ApprovedStaffVerificationReader::class, Contingent\ApprovedStaffVerificationReader::class, 'forUserInSchool', ['actor', LOCAL_CLUBS_SCHOOL]],
    'prescreen' => [Ports\PrescreenPort::class, Contingent\PrescreenPort::class, 'start', [['actor_id' => 'actor', 'school_id' => LOCAL_CLUBS_SCHOOL]]],
    'sanction' => [Ports\SanctionGate::class, Contingent\SanctionGate::class, 'permitsFastTrack', ['actor']],
    'teaching sanction' => [Ports\TeachingSanctionReader::class, Contingent\TeachingSanctionReader::class, 'hasNoActiveTeachingSanction', ['actor']],
    'school' => [Ports\SchoolReader::class, SchoolOrg\SchoolReader::class, 'get', [LOCAL_CLUBS_SCHOOL]],
    'participants' => [Ports\SchoolParticipants::class, Contingent\SchoolParticipantsReader::class, 'page', [LOCAL_CLUBS_SCHOOL, 'participant-100']],
    'membership school ids' => [SchoolMembershipReader::class, Contingent\SchoolMembershipReader::class, 'schoolIds', ['actor']],
    'membership facts' => [SchoolMembershipReader::class, Contingent\SchoolMembershipReader::class, 'inSchool', ['actor', LOCAL_CLUBS_SCHOOL]],
    'active staff' => [SchoolMembershipReader::class, Contingent\SchoolMembershipReader::class, 'activeStaffUserIds', []],
    'admin staff' => [SchoolMembershipReader::class, Contingent\SchoolMembershipReader::class, 'adminDirectorStaffUserIds', []],
    'permission role' => [SchoolPermissionReader::class, SchoolOrg\SchoolPermissionReader::class, 'roleFor', ['actor', 'app.clubs.review']],
    'permission recipients' => [SchoolPermissionReader::class, SchoolOrg\SchoolPermissionReader::class, 'actorIdsFor', ['app.clubs.review']],
    'school sweep' => [Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, 'activeSchoolIds', ['after', 17]],
    'audiences' => [Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, 'audiences', [['subject']]],
    'calendar' => [Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, 'calendar', ['2026-10-21']],
    'rooms' => [Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, 'assertRooms', [['room']]],
    'term start' => [Ports\ScheduleSource::class, SchoolOrg\ScheduleSource::class, 'termStartsOn', [new Ports\ScheduleAudience('subject', null, null, null, 'year', null, false), '2026-10-21']],
    'lessons' => [Ports\StudentLessonReader::class, Journal\StudentLessonReader::class, 'forInterval', [LOCAL_CLUBS_SCHOOL, ['student'], new DateTimeImmutable('2026-10-21T12:00:00+04:00'), new DateTimeImmutable('2026-10-21T13:00:00+04:00')]],
    'intervals' => [Ports\SchoolIntervals::class, Journal\StudentLessonReader::class, 'overlaps', [LOCAL_CLUBS_SCHOOL, [['student_id' => 'student', 'starts_at' => new DateTimeImmutable('2026-10-21T12:00:00+04:00'), 'ends_at' => new DateTimeImmutable('2026-10-21T13:00:00+04:00')]]]],
])->with(['unavailable', 'rejected']);
