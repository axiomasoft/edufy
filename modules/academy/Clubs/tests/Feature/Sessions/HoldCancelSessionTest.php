<?php

declare(strict_types=1);

use Clubs\Application\Sessions\CancelSession;
use Clubs\Application\Sessions\HoldSession;
use Clubs\Contracts\ClubLeadership;
use Clubs\Domain\Models\Club;
use Clubs\Domain\Models\ClubSession;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

it('holds a planned session for an approved leader and preserves it on repeat', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'status' => 'planned',
        'date' => '2026-09-08',
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->twice()->with($actor->id, $club->id)->andReturnTrue();
    $action = new HoldSession($leadership);

    $tenant->runFor(TenantKey::platform(), fn (): null => $action->hold(sessionId: $session->id, actorId: $actor->id, topic: 'Тема'));
    $tenant->runFor(TenantKey::platform(), fn (): null => $action->hold(sessionId: $session->id, actorId: $actor->id, topic: 'Тема'));

    $fresh = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::query()->findOrFail($session->id));
    expect($fresh->status->value)->toBe('held')
        ->and($fresh->conducted_by)->toBe($actor->id)
        ->and($fresh->topic)->toBe('Тема');
});

it('cancels a planned session for an approved leader', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'status' => 'planned',
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

    $tenant->runFor(TenantKey::platform(), fn (): null => (new CancelSession($leadership))->cancel(sessionId: $session->id, actorId: $actor->id, notes: 'Отмена'));

    expect($tenant->runFor(TenantKey::platform(), fn (): string => ClubSession::query()->findOrFail($session->id)->status->value))->toBe('cancelled');
});

it('rejects hold and cancel for a leader who is not approved for the club', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'status' => 'planned',
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->twice()->with($actor->id, $club->id)->andReturnFalse();

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => (new HoldSession($leadership))->hold(sessionId: $session->id, actorId: $actor->id)))
        ->toThrow(LogicException::class);
    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => (new CancelSession($leadership))->cancel(sessionId: $session->id, actorId: $actor->id)))
        ->toThrow(LogicException::class);
});

it('rejects holding a cancelled session', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'status' => 'cancelled',
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => (new HoldSession($leadership))->hold(sessionId: $session->id, actorId: $actor->id)))
        ->toThrow(LogicException::class, 'неотменённое');
});

it('rejects cancelling a held session', function (): void {
    $tenant = app(TenantContext::class);
    $club = $tenant->runFor(TenantKey::platform(), fn (): Club => Club::factory()->create(['school_id' => null]));
    $actor = User::factory()->create();
    $session = $tenant->runFor(TenantKey::platform(), fn (): ClubSession => ClubSession::factory()->create([
        'club_id' => $club->id,
        'school_id' => null,
        'status' => 'held',
        'conducted_by' => $actor->id,
    ]));
    $leadership = Mockery::mock(ClubLeadership::class);
    $leadership->shouldReceive('canLead')->once()->with($actor->id, $club->id)->andReturnTrue();

    expect(fn (): null => $tenant->runFor(TenantKey::platform(), fn (): null => (new CancelSession($leadership))->cancel(sessionId: $session->id, actorId: $actor->id)))
        ->toThrow(LogicException::class, 'непроведённое');
});
