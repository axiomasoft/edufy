<?php

declare(strict_types=1);

use Billing\Domain\Models\CreditEntry;
use Billing\Domain\Models\Reservation;
use Billing\Infrastructure\Messaging\BijectionRepairConsumer;
use Billing\Infrastructure\Metrics\BillingMetrics;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

beforeEach(function (): void {
    Cache::store('central')->forget('billing.reconcile.bijection_repairs.'.now()->format('Y-m-d'));
});

afterEach(fn () => app(TenantContext::class)->clear());

function billingRepairEvent(array $payload = [], ?string $school = null, string $name = 'aicore.credit.bijection_repair', int $version = 1): EventEnvelopeData
{
    return new EventEnvelopeData((string) Str::uuid7(), $name, $version, new DateTimeImmutable, $school,
        ['type' => 'system', 'id' => null], array_replace([
            'kind' => 'task_backfill', 'account_id' => (string) Str::uuid7(), 'task_id' => (string) Str::uuid7(), 'entry_id' => (string) Str::uuid7(),
        ], $payload));
}

function billingHandleRepair(EventEnvelopeData $event): string
{
    return app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(BijectionRepairConsumer::class)->handle($event));
}

it('deduplicates authenticated repair facts without mutating money', function (string $kind): void {
    $event = billingRepairEvent(['kind' => $kind]);
    expect(billingHandleRepair($event))->toBe('recorded')->and(billingHandleRepair($event))->toBe('duplicate')
        ->and(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(1)
        ->and(DB::table('carrier_inbox')->where('consumer_key', BijectionRepairConsumer::CONSUMER_KEY)->count())->toBe(1)
        ->and(CreditEntry::query()->count())->toBe(0)->and(Reservation::query()->count())->toBe(0);
})->with(['task_backfill', 'orphan_adjustment']);

it('publishes telemetry only after commit and permits retry after outer rollback', function (): void {
    $event = billingRepairEvent();
    DB::beginTransaction();
    expect(billingHandleRepair($event))->toBe('recorded')->and(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(0);
    DB::rollBack();
    expect(DB::table('carrier_inbox')->where('event_id', $event->eventId)->count())->toBe(0)
        ->and(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(0);
    DB::transaction(function () use ($event): void {
        expect(billingHandleRepair($event))->toBe('recorded')->and(billingHandleRepair($event))->toBe('duplicate')
            ->and(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(0);
    });
    expect(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(1)
        ->and(billingHandleRepair($event))->toBe('duplicate');
});

it('refuses malformed facts without claiming inbox custody', function (array $payload): void {
    expect(fn () => billingHandleRepair(billingRepairEvent($payload)))->toThrow(LogicException::class);
    expect(DB::table('carrier_inbox')->where('consumer_key', BijectionRepairConsumer::CONSUMER_KEY)->count())->toBe(0)
        ->and(app(BillingMetrics::class)->dailyBijectionRepairs())->toBe(0);
})->with([[['kind' => 'unknown']], [['entry_id' => null]], [['account_id' => 'invalid']], [['extra' => true]]]);

it('ignores other events and versions and requires the delivered tenant context', function (): void {
    $consumer = app(BijectionRepairConsumer::class);
    expect($consumer->handle(billingRepairEvent(name: 'aicore.task.completed')))->toBe('ignored')
        ->and($consumer->handle(billingRepairEvent(version: 2)))->toBe('ignored');
    $school = (string) Str::uuid7();
    $event = billingRepairEvent(school: $school);
    expect(fn () => $consumer->handle($event))->toThrow(LogicException::class);
    expect(DB::table('carrier_inbox')->where('event_id', $event->eventId)->count())->toBe(0);
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => expect($consumer->handle($event))->toBe('recorded'));
});
