<?php

declare(strict_types=1);

use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Outbox\PolicySnapshotInvalidator;
use Edufy\Runtime\CapabilityUnavailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Moderation\Infrastructure\Settings\PolicySnapshotSettings;

// settings-invariants: T1 (S1 keyset coverage), T2 (S2 monotonic remember). T4–T6 follow in 5.5/5.6.
function policyRow(): object
{
    return DB::table('carrier_policy_snapshot')->where('scope_type', 'platform')->whereNull('scope_id')->first();
}

it('T1: a fresh row answers only the keys it covers; an uncovered key is a miss, a covered null is a value', function (): void {
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 5, ['mod.appeal_window_days' => 14], [], keys: ['mod.appeal_window_days', 'mod.held_sla_hours']);

    expect($store->fresh('platform', null, ['mod.appeal_window_days']))->not->toBeNull()
        ->and($store->fresh('platform', null, ['mod.held_sla_hours']))->not->toBeNull()
        ->and($store->fresh('platform', null, ['mod.pending_ttl_hours']))->toBeNull()
        ->and($store->fresh('platform', null, ['mod.appeal_window_days', 'mod.pending_ttl_hours']))->toBeNull();
});

it('T2: a late older reply never rolls the snapshot back; the same version merges keysets', function (): void {
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 7, ['a.key' => 2], [], keys: ['a.key']);
    $store->remember('platform', null, 6, ['a.key' => 1, 'b.key' => 1], [], keys: ['a.key', 'b.key']);
    $row = policyRow();
    expect((int) $row->version)->toBe(7)
        ->and(json_decode($row->values, true))->toBe(['a.key' => 2])
        ->and($store->fresh('platform', null, ['b.key']))->toBeNull();

    $store->remember('platform', null, 7, ['b.key' => 3], [], keys: ['b.key']);
    $row = policyRow();
    expect((int) $row->version)->toBe(7)
        ->and(json_decode($row->values, true))->toEqual(['a.key' => 2, 'b.key' => 3])
        ->and(json_decode($row->keys, true))->toBe(['a.key', 'b.key']);

    expect(fn () => $store->remember('platform', null, 7, ['a.key' => 9], [], keys: ['a.key']))->toThrow(LogicException::class);
    expect(json_decode(policyRow()->values, true))->toEqual(['a.key' => 2, 'b.key' => 3]);

    $store->remember('platform', null, 8, ['a.key' => 4], [], keys: ['a.key']);
    expect((int) policyRow()->version)->toBe(8)
        ->and(json_decode(policyRow()->keys, true))->toBe(['a.key']);
});

it('T4: snapshot_changed marks stale only rows meeting changed_keys; a duplicate or older event changes nothing; remember keeps a newer stale revision', function (): void {
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 5, ['a.key' => 1], [], keys: ['a.key']);
    $school = (string) Str::uuid();
    $store->remember('school', $school, 5, ['b.key' => 1], [], keys: ['b.key']);

    expect($store->markStale(['a.key'], 9))->toBe(1)
        ->and($store->fresh('platform', null, ['a.key']))->toBeNull()
        ->and($store->fresh('school', $school, ['b.key']))->not->toBeNull()
        ->and($store->markStale(['a.key'], 9))->toBe(0)
        ->and($store->markStale(['a.key'], 8))->toBe(0)
        ->and((int) policyRow()->stale_revision)->toBe(9);

    $store->remember('platform', null, 7, ['a.key' => 2], [], keys: ['a.key']);
    expect($store->fresh('platform', null, ['a.key']))->toBeNull();
    $store->remember('platform', null, 9, ['a.key' => 3], [], keys: ['a.key']);
    expect($store->fresh('platform', null, ['a.key']))->not->toBeNull()
        ->and(policyRow()->stale_revision)->toBeNull();
});

it('T5: in an open transaction a stale strict key fails closed, a stale non-strict key serves the last value, no pull', function (): void {
    config(['wire.platform.url' => 'http://127.0.0.1:9']);
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 5, ['mod.appeal_window_days' => 14, 'mod.held_sla_hours' => 24], [], keys: ['mod.appeal_window_days', 'mod.held_sla_hours'], strictKeys: ['mod.held_sla_hours']);
    $store->markStale(['mod.appeal_window_days'], 6);
    $settings = app(PolicySnapshotSettings::class);
    $read = fn (string $key) => app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => DB::transaction(fn () => $settings->resolve($key, ['platform' => null])));

    expect($read('mod.appeal_window_days'))->toBe(14);
    expect(fn () => $read('mod.held_sla_hours'))->toThrow(CapabilityUnavailable::class);
    expect(fn () => $read('mod.pending_ttl_hours'))->toThrow(CapabilityUnavailable::class);
});

it('T6: Platform unavailable and no row fails closed with CapabilityUnavailable, never a default; a stale non-strict row is served', function (): void {
    config(['wire.platform.url' => 'http://127.0.0.1:9']);
    $settings = app(PolicySnapshotSettings::class);
    $read = fn (string $key) => app(TenantContext::class)->runFor(TenantKey::platform(),
        fn () => $settings->resolve($key, ['platform' => null]));

    expect(fn () => $read('mod.appeal_window_days'))->toThrow(CapabilityUnavailable::class);

    app(PolicySnapshot::class)->remember('platform', null, 5, ['mod.appeal_window_days' => 14], [], keys: ['mod.appeal_window_days']);
    app(PolicySnapshot::class)->markStale(['mod.appeal_window_days'], 6);
    expect($read('mod.appeal_window_days'))->toBe(14);
});

it('T4: the snapshot_changed consumer marks rows stale once per event id (inbox dedup)', function (): void {
    $store = app(PolicySnapshot::class);
    $store->remember('platform', null, 5, ['mod.appeal_window_days' => 14], [], keys: ['mod.appeal_window_days']);
    $event = fn (string $id, int $revision): EventEnvelopeData => new EventEnvelopeData(
        eventId: $id, name: 'platform.settings.snapshot_changed', schemaVersion: 1, occurredAt: new DateTimeImmutable,
        schoolId: null, actor: ['type' => 'system', 'id' => null],
        payload: ['scope_level' => 'platform', 'scope_id' => null, 'revision' => $revision, 'changed_keys' => ['mod.appeal_window_days']],
    );
    $handler = app(PolicySnapshotInvalidator::class);
    $id = (string) Str::uuid7();

    $handler->handle($event($id, 7));
    $handler->handle($event($id, 7));

    expect($store->fresh('platform', null, ['mod.appeal_window_days']))->toBeNull()
        ->and((int) policyRow()->stale_revision)->toBe(7)
        ->and(DB::table('carrier_inbox')->where('event_id', $id)->count())->toBe(1);
});

it('S4: a consumer service registers the snapshot_changed invalidator as a local handler', function (): void {
    $handler = app(EventRegistry::class)->subscriber(PolicySnapshotInvalidator::CONSUMER_KEY);

    expect($handler[0] ?? null)->toBeInstanceOf(PolicySnapshotInvalidator::class);
});
