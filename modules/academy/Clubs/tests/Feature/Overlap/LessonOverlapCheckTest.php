<?php

declare(strict_types=1);

use Clubs\Application\Overlap\LessonOverlapCheck;
use Clubs\Application\Ports\Platform\SettingsPort;
use Clubs\Application\Ports\School\StudentLessonData;
use Clubs\Application\Ports\School\StudentLessonReader;
use Clubs\Application\Ports\School\StudentLessonReadResult;
use Clubs\Application\Ports\School\StudentLessonReadState;
use Edufy\Kernel\Audit\AuditKey;
use Edufy\Kernel\Audit\AuditPort;

afterEach(function (): void {
    Mockery::close();
});

it('does not invoke the lesson reader when overlap checks are off', function (): void {
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->andReturn('off');
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldNotReceive('forInterval');
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));

    $result = (new LessonOverlapCheck($settings, $reader, $audit))->check(
        schoolId: '00000000-0000-4000-8000-000000000001', studentIds: ['00000000-0000-4000-8000-000000000002'],
        startsAt: new DateTimeImmutable('2026-09-08T15:00:00+03:00'), endsAt: new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    );

    expect($result->outcome)->toBe('unchecked');
});

it('reports a complete lesson overlap and blocks it only in enforce mode', function (): void {
    $student = '00000000-0000-4000-8000-000000000002';
    $start = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $end = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->andReturn('enforce');
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldReceive('forInterval')->once()->andReturn([$student => new StudentLessonReadResult(
        studentId: $student, schoolId: '00000000-0000-4000-8000-000000000001', startsAt: $start, endsAt: $end,
        state: StudentLessonReadState::Complete, lessons: [new StudentLessonData(
            classSubjectId: '00000000-0000-4000-8000-000000000003', sessionId: null,
            startsAt: new DateTimeImmutable('2026-09-08T15:30:00+03:00'), endsAt: new DateTimeImmutable('2026-09-08T16:30:00+03:00'),
        )], reason: null,
    )]);
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));

    $result = (new LessonOverlapCheck($settings, $reader, $audit))->check(
        schoolId: '00000000-0000-4000-8000-000000000001', studentIds: [$student], startsAt: $start, endsAt: $end,
    );

    expect($result->outcome)->toBe('conflict');
    expect($result->blocksWrite())->toBeTrue();
});

it('audits not applicable overlap for a school club when the owner read says enrollment does not apply', function (): void {
    $student = '00000000-0000-4000-8000-000000000002';
    $start = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $end = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->andReturn('warn');
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldReceive('forInterval')->once()->andReturn([$student => new StudentLessonReadResult(
        studentId: $student, schoolId: '00000000-0000-4000-8000-000000000001', startsAt: $start, endsAt: $end,
        state: StudentLessonReadState::NotApplicable, lessons: [], reason: 'no_enrollment_in_club_school',
    )]);
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));

    $result = (new LessonOverlapCheck($settings, $reader, $audit))->check(
        schoolId: '00000000-0000-4000-8000-000000000001', studentIds: [$student], startsAt: $start, endsAt: $end,
    );

    expect($result->outcome)->toBe('not_applicable')->and($result->reason)->toBe('no_enrollment_in_club_school')->and($result->blocksWrite())->toBeFalse();
});

it('allows a clear overlap read in warn mode without blocking the write', function (): void {
    $student = '00000000-0000-4000-8000-000000000002';
    $start = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $end = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->andReturn('warn');
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldReceive('forInterval')->once()->andReturn([$student => new StudentLessonReadResult(
        studentId: $student, schoolId: '00000000-0000-4000-8000-000000000001', startsAt: $start, endsAt: $end,
        state: StudentLessonReadState::Complete, lessons: [new StudentLessonData(
            classSubjectId: '00000000-0000-4000-8000-000000000003', sessionId: null,
            startsAt: new DateTimeImmutable('2026-09-08T16:00:00+03:00'), endsAt: new DateTimeImmutable('2026-09-08T17:00:00+03:00'),
        )], reason: null,
    )]);
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));

    $result = (new LessonOverlapCheck($settings, $reader, $audit))->check(
        schoolId: '00000000-0000-4000-8000-000000000001', studentIds: [$student], startsAt: $start, endsAt: $end,
    );

    expect($result->outcome)->toBe('clear')->and($result->blocksWrite())->toBeFalse();
});

it('keeps an unavailable owner read distinct from a clear result in warn mode', function (): void {
    $student = '00000000-0000-4000-8000-000000000002';
    $start = new DateTimeImmutable('2026-09-08T15:00:00+03:00');
    $end = new DateTimeImmutable('2026-09-08T16:00:00+03:00');
    $settings = Mockery::mock(SettingsPort::class);
    $settings->shouldReceive('resolve')->once()->andReturn('warn');
    $reader = Mockery::mock(StudentLessonReader::class);
    $reader->shouldReceive('forInterval')->once()->andReturn([$student => new StudentLessonReadResult(
        studentId: $student, schoolId: '00000000-0000-4000-8000-000000000001', startsAt: $start, endsAt: $end,
        state: StudentLessonReadState::Unavailable, lessons: [], reason: 'owner_unavailable',
    )]);
    $audit = Mockery::mock(AuditPort::class);
    $audit->shouldReceive('write')->once()->andReturn(new AuditKey(1, new DateTimeImmutable));

    $result = (new LessonOverlapCheck($settings, $reader, $audit))->check(
        schoolId: '00000000-0000-4000-8000-000000000001', studentIds: [$student], startsAt: $start, endsAt: $end,
    );

    expect($result->outcome)->toBe('unavailable')->and($result->reason)->toBe('owner_unavailable')->and($result->blocksWrite())->toBeFalse();
});
