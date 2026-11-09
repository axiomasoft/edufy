<?php

declare(strict_types=1);

use Clubs\Application\Materialization\PlannedSessionReconciliation;
use Clubs\Application\Materialization\SessionUpsert;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;

require_once dirname(__DIR__, 2).'/Support/functions.php';

beforeEach(fn () => clubsOwnerWorld($this));
afterEach(fn () => clubsOwnerRestore());

it('never overwrites held or cancelled club sessions during materialization', function (): void {
    $school = clubsSchool();
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $held = ClubSession::query()->create([
            'club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08',
            'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'status' => 'held', 'topic' => 'Сохранить',
        ]);
        $cancelled = ClubSession::query()->create([
            'club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-09',
            'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'status' => 'cancelled', 'notes' => 'Отмена',
        ]);
        expect(app(SessionUpsert::class)->write([
            'club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-08',
            'starts_at' => '15:00:00', 'ends_at' => '17:00:00', 'status' => 'planned',
        ]))->toBe('protected');
        expect(app(SessionUpsert::class)->write([
            'club_id' => $club->id, 'school_id' => $school->id, 'date' => '2026-09-09',
            'starts_at' => '15:00:00', 'ends_at' => '17:00:00', 'status' => 'planned',
        ]))->toBe('protected');

        expect($held->fresh()->getAttribute('topic'))->toBe('Сохранить');
        expect($held->fresh()->getAttribute('ends_at'))->toBe('16:00:00');
        expect($cancelled->fresh()->getAttribute('notes'))->toBe('Отмена');
        expect($cancelled->fresh()->getAttribute('status')->value)->toBe('cancelled');
    });
});

it('does not reconcile sessions without a schedule row through SessionUpsert alone', function (): void {
    $school = clubsSchool();
    $tenant = app(TenantContext::class);

    $tenant->runFor(new TenantKey('school', $school->id), function () use ($school): void {
        $club = Club::factory()->create(['school_id' => $school->id]);
        $adhoc = ClubSession::query()->create([
            'club_id' => $club->id, 'school_id' => $school->id, 'schedule_id' => null,
            'date' => '2026-09-08', 'starts_at' => '15:00:00', 'ends_at' => '16:00:00', 'status' => 'planned',
        ]);

        expect(app(PlannedSessionReconciliation::class)->cancelStale(
            clubId: $club->id,
            start: new DateTimeImmutable('2026-09-08'),
            end: new DateTimeImmutable('2026-09-08'),
            expectedKeys: [],
        ))->toBe(0)
            ->and($adhoc->fresh()->status->value)->toBe('planned');
    });
});
