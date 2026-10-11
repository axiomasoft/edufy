<?php

declare(strict_types=1);

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use SchoolOrg\Contracts\ScheduleSource;
use SchoolOrg\Contracts\SchoolReader;
use SchoolOrg\Domain\Models\School;
use Timetable\Application\Materialization\BuildSessionCandidates;
use Timetable\Application\Materialization\CalendarPolicy;
use Timetable\Application\Ports\Platform\SettingsPort;
use Timetable\Infrastructure\LessonWindowReader;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

function lessonWindowCandidates(): BuildSessionCandidates
{
    return new BuildSessionCandidates(Mockery::mock(ScheduleSource::class), new CalendarPolicy);
}

it('fails closed when the owner cannot provide a school timezone', function (): void {
    $schoolId = '00000000-0000-4000-8000-000000000001';
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('isPlatform')->once()->andReturnFalse();
    $tenant->shouldReceive('schoolId')->andReturn($schoolId);
    $tenant->shouldReceive('assertSchool')->once()->with($schoolId);
    $schools = Mockery::mock(SchoolReader::class);
    $schools->shouldReceive('get')->once()->with($schoolId)->andReturn(null);
    $settings = Mockery::mock(SettingsPort::class);
    $candidates = lessonWindowCandidates();

    $result = (new LessonWindowReader($tenant, $schools, $settings, $candidates))->effectiveForInterval(
        $schoolId,
        new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
        new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    );

    expect($result->complete)->toBeFalse()->and($result->reason)->toBe('unknown_timezone');
});

it('rejects a foreign school before timetable materialization', function (): void {
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('isPlatform')->once()->andReturnFalse();
    $tenant->shouldReceive('schoolId')->once()->andReturn('00000000-0000-4000-8000-000000000099');
    $reader = new LessonWindowReader(
        $tenant,
        Mockery::mock(SchoolReader::class),
        Mockery::mock(SettingsPort::class),
        lessonWindowCandidates(),
    );

    expect(fn (): mixed => $reader->effectiveForInterval(
        '00000000-0000-4000-8000-000000000001',
        new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
        new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    ))->toThrow(LogicException::class);
});

it('rejects platform context before timetable materialization', function (): void {
    $tenant = Mockery::mock(TenantContext::class);
    $tenant->shouldReceive('isPlatform')->once()->andReturnTrue();
    $tenant->shouldNotReceive('schoolId');
    $tenant->shouldNotReceive('assertSchool');
    $reader = new LessonWindowReader(
        $tenant,
        Mockery::mock(SchoolReader::class),
        Mockery::mock(SettingsPort::class),
        lessonWindowCandidates(),
    );

    expect(fn (): mixed => $reader->effectiveForInterval(
        '00000000-0000-4000-8000-000000000001',
        new DateTimeImmutable('2026-09-08T15:00:00+03:00'),
        new DateTimeImmutable('2026-09-08T16:00:00+03:00'),
    ))->toThrow(LogicException::class);
});

it('does not leak scoped reader state across school contexts in one worker', function (): void {
    $tenant = app(TenantContext::class);
    $schoolA = School::factory()->create(['timezone' => 'Europe/Volgograd']);
    $schoolB = School::factory()->create(['timezone' => 'Europe/Volgograd']);

    $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): LessonWindowReader => app(LessonWindowReader::class));
    $tenant->runFor(new TenantKey('school', $schoolB->id), fn (): LessonWindowReader => app(LessonWindowReader::class));
    $restored = $tenant->runFor(new TenantKey('school', $schoolA->id), fn (): string => app(TenantContext::class)->key()->storedId() ?? '');

    expect($restored)->toBe($schoolA->id);
});
