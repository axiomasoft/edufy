<?php

declare(strict_types=1);

use Billing\Application\Reservations\ReserveCredits;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\Reservation;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(fn () => BillingPolicy::forPlatform());

afterEach(fn () => app(TenantContext::class)->clear());

it('refuses to drop reservation custody including expired and terminal history', function (string $state): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($state): void {
        $account = CreditAccount::factory()->create(['balance' => '10.0000']);
        $row = app(ReserveCredits::class)->reserve('ai', (string) Str::uuid7(), str_repeat('a', 64), $account->id, 100, 'ai.run', 1)['reservation'];
        $row->forceFill(['state' => $state])->save();
        $root = dirname((new ReflectionClass(Reservation::class))->getFileName(), 4);
        $migration = require $root.'/database/migrations/2026_10_15_040000_create_bil_reservations_table.php';
        try {
            $migration->down();
            test()->fail('Reservation custody was discarded.');
        } catch (QueryException $error) {
            expect($error->errorInfo[0] ?? null)->toBe('23514');
        }
        expect($row->fresh()->operation_id)->toBe($row->operation_id)->and($row->fresh()->state)->toBe($state);
    });
})->with(['reserved', 'expired', 'captured', 'released']);
