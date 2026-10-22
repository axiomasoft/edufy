<?php

declare(strict_types=1);

use Clubs\Application\Materialization\MaterializeClubSessionsJob;
use Clubs\Application\Schedule\OpenScheduleRow;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubMember;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

require_once dirname(__DIR__, 2).'/Support/functions.php';

beforeEach(fn () => clubsOwnerWorld($this, ['sch.materialization_horizon_days' => 14]));
afterEach(fn () => clubsOwnerRestore());

it('rejects overlapping effective rows for one club weekday', function (): void {
    $school = clubsSchool();
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $writer = app(OpenScheduleRow::class);
        $writer->open(clubId: $club->id, attributes: [
            'weekday' => 2, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'valid_from' => '2026-09-01',
        ]);

        expect(fn () => $writer->open(clubId: $club->id, attributes: [
            'weekday' => 2, 'starts_at' => '15:30:00', 'ends_at' => '16:30:00', 'valid_from' => '2026-09-01',
        ]))->toThrow(LogicException::class);
    });
});

it('permits close then open at the temporal boundary and never reopens a closed row', function (): void {
    $school = clubsSchool();
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $writer = app(OpenScheduleRow::class);
        $first = $writer->open(clubId: $club->id, attributes: [
            'weekday' => 2,
            'starts_at' => '15:00:00',
            'ends_at' => '16:00:00',
            'valid_from' => '2026-09-01',
        ]);
        $writer->close(scheduleId: $first, validTo: '2026-09-08');
        $second = $writer->open(clubId: $club->id, attributes: [
            'weekday' => 2,
            'starts_at' => '15:00:00',
            'ends_at' => '16:00:00',
            'valid_from' => '2026-09-08',
        ]);

        expect($second)->not->toBe($first);
        expect(fn (): null => $writer->close(scheduleId: $first, validTo: '2026-09-15'))
            ->toThrow(LogicException::class, 'нельзя переоткрыть');
    });
});

it('leaves close schedule semantics unchanged while materialization reconciles stale planned slots', function (): void {
    $school = clubsSchool();
    $tenant = app(TenantContext::class);
    $day = now('Europe/Moscow')->toDateString();
    $weekday = (int) now('Europe/Moscow')->isoWeekday();

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school, $day, $weekday): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $student = clubsAccount();
        ClubMember::factory()->create([
            'club_id' => $club->id, 'student_id' => $student->id, 'school_id' => $school->id,
            'status' => 'active', 'joined_at' => now()->subDay(), 'created_by' => $student->id,
        ]);
        $writer = app(OpenScheduleRow::class);
        $first = $writer->open(clubId: $club->id, attributes: [
            'weekday' => $weekday, 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'valid_from' => now()->subMonth()->toDateString(),
        ]);
        app(MaterializeClubSessionsJob::class)->materialize(clubId: $club->id, from: $day, to: $day);
        $stale = ClubSession::query()->where('starts_at', '15:00:00')->sole();
        $writer->close(scheduleId: $first, validTo: $day);
        $writer->open(clubId: $club->id, attributes: [
            'weekday' => $weekday, 'starts_at' => '17:00:00', 'ends_at' => '18:00:00', 'valid_from' => $day,
        ]);
        app(MaterializeClubSessionsJob::class)->materialize(clubId: $club->id, from: $day, to: $day);

        expect($stale->fresh()->status->value)->toBe('cancelled')
            ->and(ClubSession::query()->where('starts_at', '17:00:00')->where('status', 'planned')->exists())->toBeTrue();
    });
});
