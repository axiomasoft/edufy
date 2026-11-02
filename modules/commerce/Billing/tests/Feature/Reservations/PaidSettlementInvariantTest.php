<?php

declare(strict_types=1);

use Billing\Application\Reservations\ReservationRejected;
use Billing\Application\Reservations\ReserveCredits;
use Billing\Application\Reservations\SettleReservation;
use Billing\Contracts\CreditLedger;
use Billing\Contracts\CreditLedgerQuery;
use Billing\Domain\Models\CreditAccount;
use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Detectors\ConsumeWithoutReferenceDetector;
use Billing\Infrastructure\Gate\GateMetrics;
use Billing\Tests\Support\BillingPolicy;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\TestResourceGuard;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    BillingPolicy::forPlatform();
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $this->account = CreditAccount::factory()->create(['balance' => '0.0000']);
        app(CreditLedger::class)->grant($this->account->id, '20.0000', '2026-09');
    });
});

afterEach(fn () => app(TenantContext::class)->clear());

/** Native Commerce custody only; AI task references are opaque and never queried here. */
function paidInvariantReserve(string $account, int $minor = 30000): Reservation
{
    return app(ReserveCredits::class)->reserve('ai', (string) Str::uuid7(), str_repeat('a', 64), $account, $minor, 'ai.run', 300)['reservation'];
}

/** Exercise existing owner-local query code without enabling a foreign AI scan. */
function withPaidLedgerQuery(callable $check): void
{
    $catalog = ServiceCatalog::read('capabilities.json');
    foreach (['consumeEntryId', 'entriesFor'] as $method) {
        $catalog['capabilities']['commerce.infrastructure.ledger.ledgerqueryrepository.'.$method] = [
            'available' => true, 'owner' => 'commerce', 'reason' => 'Local canonical ledger lookup only',
        ];
    }
    $temporary = TestResourceGuard::storageRoot().'/paid-ledger-query-'.bin2hex(random_bytes(4));
    mkdir($temporary.'/bootstrap/catalog', 0700, true);
    foreach (['modules.json', 'data-ownership.json'] as $file) {
        file_put_contents($temporary.'/bootstrap/catalog/'.$file, json_encode(ServiceCatalog::read($file), JSON_THROW_ON_ERROR));
    }
    file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
    $previous = base_path();
    try {
        app()->setBasePath($temporary);
        $check(app(CreditLedgerQuery::class));
    } finally {
        app()->setBasePath($previous);
    }
}

it('preserves canon A.7 with 75 funded reservations and 45 denials without AI slots', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $account = CreditAccount::factory()->create(['balance' => '75.0000']);
        $denialsBefore = app(GateMetrics::class)->dailyDenials();
        $denied = 0;
        foreach (range(1, 120) as $attempt) {
            try {
                paidInvariantReserve($account->id, 10000);
            } catch (ReservationRejected $error) {
                expect($error->reason)->toBe('commerce.insufficient_credits');
                $denied++;
            }
        }
        expect(Reservation::query()->where('account_ref', $account->id)->count())->toBe(75)
            ->and((int) Reservation::query()->where('account_ref', $account->id)->sum('amount_minor'))->toBe(750000)
            ->and($denied)->toBe(45)->and($account->fresh()->balance)->toBe('75.0000')
            ->and(app(GateMetrics::class)->dailyDenials() - $denialsBefore)->toBe(45);
    });
});

it('keeps expired custody funded until explicit settlement and leaves its history intact', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id, 200000);
        $this->travel(301)->seconds();
        expect(app(SettleReservation::class)->status('ai', $row->id)->state)->toBe('expired')
            ->and(fn () => paidInvariantReserve($this->account->id, 1))->toThrow(ReservationRejected::class)
            ->and($row->fresh()->state)->toBe('reserved');
        app(SettleReservation::class)->release('ai', $row->id);
        expect($row->fresh()->state)->toBe('released')->and($this->account->fresh()->balance)->toBe('20.0000');
        expect(paidInvariantReserve($this->account->id, 200000)->amount_minor)->toBe(200000)
            ->and(Reservation::query()->whereKey($row->id)->exists())->toBeTrue();
    });
});

it('aggregates only unsettled owning reservations including expired holds', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $capacity = null;
        DB::listen(function (QueryExecuted $query) use (&$capacity): void {
            if (str_starts_with($query->sql, 'select sum(') && str_contains($query->sql, 'bil_reservations')) {
                $capacity = ['sql' => $query->sql, 'bindings' => $query->bindings];
            }
        });
        $reserved = paidInvariantReserve($this->account->id, 30000);
        $expired = paidInvariantReserve($this->account->id, 40000);
        $released = paidInvariantReserve($this->account->id, 50000);
        app(SettleReservation::class)->release('ai', $released->id);
        Reservation::query()->whereKey($expired->id)->update(['lease_until' => now()->subMinute()]);
        expect(app(SettleReservation::class)->status('ai', $expired->id)->state)->toBe('expired');
        $query = Reservation::query()->where('account_ref', $this->account->id)->whereIn('state', ['reserved', 'expired']);
        expect((int) (clone $query)->sum('amount_minor'))->toBe(70000)
            ->and(DB::select('EXPLAIN '.$query->toSql(), $query->getBindings())[0]->{'QUERY PLAN'})->toContain('bil_reservations')
            ->and($reserved->fresh()->state)->toBe('reserved');
        paidInvariantReserve($this->account->id, 130000);
        expect(fn () => paidInvariantReserve($this->account->id, 1))->toThrow(ReservationRejected::class);
        // Explain the actual capacity query emitted by ReserveCredits, including its real owner/state bindings.
        expect($capacity)->not->toBeNull();
        $plan = implode("\n", array_column(DB::select('EXPLAIN '.$capacity['sql'], $capacity['bindings']), 'QUERY PLAN'));
        expect($capacity['bindings'])->toBe([$this->account->id, 'reserved', 'expired'])
            ->and($plan)->toContain('Aggregate', 'bil_reservations')->not->toContain('ai_tasks');
    });
});

it('denies an unknown account without creating a reservation or consuming money', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect(fn () => paidInvariantReserve((string) Str::uuid7()))->toThrow(ReservationRejected::class)
            ->and(Reservation::query()->count())->toBe(0)->and(CreditEntry::query()->where('entry_type', 'consume')->count())->toBe(0);
    });
});

it('links exactly one canonical consume to the captured reservation and its paying account', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        expect(CreditEntry::query()->where('entry_type', 'consume')->count())->toBe(0);
        $settle = app(SettleReservation::class);
        $settle->capture('ai', $row->id, 25000);
        $settle->capture('ai', $row->id, 25000);
        $entry = CreditEntry::query()->where('entry_type', 'consume')->sole();
        withPaidLedgerQuery(function (CreditLedgerQuery $query) use ($row, $entry): void {
            expect($query->consumeEntryId(SettleReservation::REFERENCE_TYPE, $row->id))->toBe($entry->id)
                ->and($query->consumeEntryId('AiCore\\Domain\\Models\\AiTask', $row->id))->toBeNull();
            $fact = $query->entriesFor($this->account->id)->sole(fn ($item): bool => $item->id === $entry->id);
            expect($fact->accountId)->toBe($this->account->id)->and($fact->referenceId)->toBe($row->id)
                ->and($fact->delta)->toBe('-2.5000');
        });
        expect($entry->reference_type)->toBe(SettleReservation::REFERENCE_TYPE)->and($entry->reference_id)->toBe($row->id)
            ->and($entry->account_id)->toBe($this->account->id)->and($entry->delta)->toBe('-2.5000')
            ->and($this->account->fresh()->balance)->toBe('17.5000')->and($row->fresh()->captured_minor)->toBe(25000)
            ->and(fn () => $settle->capture('ai', $row->id, 20000))->toThrow(ReservationRejected::class)
            ->and(fn () => $settle->release('ai', $row->id))->toThrow(ReservationRejected::class);
    });
});

it('releases without a consume and refuses a late capture or a foreign caller', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        $settle = app(SettleReservation::class);
        expect(fn () => $settle->capture('ai', (string) Str::uuid7(), 30000))->toThrow(ReservationRejected::class);
        expect(fn () => $settle->capture('school', $row->id, 30000))->toThrow(ReservationRejected::class);
        $settle->release('ai', $row->id);
        $settle->release('ai', $row->id);
        expect(fn () => $settle->capture('ai', $row->id, 30000))->toThrow(ReservationRejected::class)
            ->and(CreditEntry::query()->where('entry_type', 'consume')->count())->toBe(0)
            ->and($this->account->fresh()->balance)->toBe('20.0000')->and($row->fresh()->state)->toBe('released');
    });
});

it('rejects a duplicate consume reference through the physical unique index', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        app(SettleReservation::class)->capture('ai', $row->id, 30000);
        expect(fn () => app(CreditLedger::class)->consume($this->account->id, '3.0000', SettleReservation::REFERENCE_TYPE, $row->id))
            ->toThrow(UniqueConstraintViolationException::class);
        expect($this->account->fresh()->balance)->toBe('17.0000')
            ->and(CreditEntry::query()->where('reference_id', $row->id)->count())->toBe(1);
    });
});

it('rejects reference-less consumes before appending or changing the balance', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        expect(fn () => app(CreditLedger::class)->consume($this->account->id, '1.0000', '', ''))
            ->toThrow(LogicException::class, 'Consume entries require a non-empty reference.');
        expect($this->account->fresh()->balance)->toBe('20.0000')
            ->and(CreditEntry::query()->where('entry_type', 'consume')->count())->toBe(0);
    });
});

it('detects an injected unreferenced consume while ignoring a valid canonical capture', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        app(SettleReservation::class)->capture('ai', $row->id, 30000);
        expect(fn () => app(ConsumeWithoutReferenceDetector::class)->entryIds())->toThrow(CapabilityUnavailable::class);
        $catalog = ServiceCatalog::read('capabilities.json');
        $capability = 'commerce.infrastructure.detectors.consumewithoutreferencedetector.entryIds';
        $catalog['capabilities'][$capability] = ['available' => true, 'owner' => 'commerce', 'reason' => 'test-only local ledger detector'];
        $temporary = TestResourceGuard::storageRoot().'/paid-detector-catalog';
        mkdir($temporary.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $temporary.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($temporary.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $previous = base_path();
        try {
            app()->setBasePath($temporary);
            expect(app(ConsumeWithoutReferenceDetector::class)->entryIds())->toBe([]);
            $tail = CreditEntry::query()->where('account_id', $this->account->id)->orderByDesc('seq')->firstOrFail();
            $id = (string) Str::uuid7();
            // Deliberate imported-history violation: the public append API above refuses this shape.
            DB::table('bil_credit_entries')->insert(['id' => $id, 'account_id' => $this->account->id, 'prev_entry_id' => $tail->id,
                'seq' => $tail->seq + 1, 'delta' => '-1.0000', 'balance_after' => '16.0000', 'entry_type' => 'consume',
                'reference_type' => null, 'reference_id' => null, 'created_at' => now()]);
            expect(app(ConsumeWithoutReferenceDetector::class)->entryIds())->toBe([$id]);
        } finally {
            app()->setBasePath($previous);
        }
    });
});

it('rolls back capture state ledger and balance together when the owning transaction fails', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        expect(fn () => DB::transaction(function () use ($row): void {
            app(SettleReservation::class)->capture('ai', $row->id, 30000);
            throw new RuntimeException('post-consume failure');
        }))->toThrow(RuntimeException::class, 'post-consume failure');
        expect($row->fresh()->state)->toBe('reserved')->and($row->fresh()->captured_minor)->toBeNull()
            ->and($this->account->fresh()->balance)->toBe('20.0000')
            ->and(CreditEntry::query()->where('account_id', $this->account->id)->count())->toBe(1);
        withPaidLedgerQuery(fn (CreditLedgerQuery $query) => expect($query->consumeEntryId(SettleReservation::REFERENCE_TYPE, $row->id))->toBeNull());
        app(SettleReservation::class)->capture('ai', $row->id, 30000);
        expect($row->fresh()->state)->toBe('captured')->and($this->account->fresh()->balance)->toBe('17.0000')
            ->and(CreditEntry::query()->where('reference_id', $row->id)->count())->toBe(1);
        withPaidLedgerQuery(fn (CreditLedgerQuery $query) => expect($query->consumeEntryId(SettleReservation::REFERENCE_TYPE, $row->id))
            ->toBe(CreditEntry::query()->where('reference_id', $row->id)->sole()->id));
    });
});

it('restores reserved custody when a ledger failure follows the terminal reservation write', function (): void {
    app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
        $row = paidInvariantReserve($this->account->id);
        // Force the real ledger to fail after SettleReservation has saved captured, without mocking money.
        DB::statement("ALTER TABLE bil_credit_entries ADD CONSTRAINT paid_capture_failure CHECK (entry_type <> 'consume')");
        try {
            expect(fn () => app(SettleReservation::class)->capture('ai', $row->id, 30000))->toThrow(QueryException::class);
            expect($row->fresh()->state)->toBe('reserved')->and($row->fresh()->captured_minor)->toBeNull()
                ->and($this->account->fresh()->balance)->toBe('20.0000')->and(CreditEntry::query()->where('entry_type', 'consume')->count())->toBe(0);
        } finally {
            DB::statement('ALTER TABLE bil_credit_entries DROP CONSTRAINT paid_capture_failure');
        }
    });
});
