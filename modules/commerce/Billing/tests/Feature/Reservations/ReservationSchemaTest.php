<?php

declare(strict_types=1);

use Billing\Domain\Models\Reservation;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/** C4.1 U1a: bil_reservations is idempotent per caller operation and keeps explicit states; commerce has a wire kernel. */
function reservationRow(array $overrides = []): array
{
    return $overrides + [
        'caller' => 'ai', 'operation_id' => (string) Str::uuid7(), 'request_hash' => str_repeat('a', 64), 'account_ref' => 'acct-1',
        'amount_minor' => 500, 'currency' => 'RUB', 'purpose' => 'ai.run', 'lease_until' => now()->addMinutes(5),
    ];
}

it('allows one reservation per caller operation and the same operation id for another caller', function (): void {
    $row = reservationRow();
    $first = Reservation::query()->create($row);
    expect($first->state ?? $first->fresh()->state)->toBe('reserved')
        ->and(fn () => DB::transaction(fn () => Reservation::query()->create(['request_hash' => str_repeat('b', 64)] + $row)))->toThrow(QueryException::class)
        ->and(Reservation::query()->create(['caller' => 'content'] + $row)->exists)->toBeTrue();
});

it('rejects unknown states and non-positive amounts', function (): void {
    expect(fn () => DB::transaction(fn () => Reservation::query()->create(reservationRow(['state' => 'pending']))))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => Reservation::query()->create(reservationRow(['amount_minor' => 0]))))->toThrow(QueryException::class);
});

it('boots the commerce wire kernel', function (): void {
    expect(app(WireKernel::class))->toBeInstanceOf(WireKernel::class);
});
