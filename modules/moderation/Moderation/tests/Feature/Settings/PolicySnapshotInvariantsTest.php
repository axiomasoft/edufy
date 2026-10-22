<?php

declare(strict_types=1);

use Edufy\Outbox\PolicySnapshot;
use Illuminate\Support\Facades\DB;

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
