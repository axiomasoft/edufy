<?php

declare(strict_types=1);

use AiCore\Application\Ports\Commerce\CommerceReservations;
use AiCore\Application\Ports\Commerce\ReservationAnswer;
use AiCore\Application\Run\ReconcileRunIntents;
use AiCore\Application\Run\RecordRunIntent;
use AiCore\Application\Run\ReserveRunIntent;
use AiCore\Domain\Models\AiRunIntent;
use AiCore\Tests\Support\SchoolRef;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;

// DatabaseMigrations, not RefreshDatabase: the reserve step must run outside any local transaction, as in production
// (every AiCore down() works since C4.2-DB; the gate db step proves it with migrate:reset, C10).
uses(ServiceTestCase::class, DatabaseMigrations::class)->group('AiRunIntent');

/** Commerce double at the port: answers in order and records every operation id it was asked with. */
function runIntentCommerce(ReservationAnswer ...$answers): object
{
    $double = new class($answers) implements CommerceReservations
    {
        /** @var list<string> */
        public array $calls = [];

        /** @param list<ReservationAnswer> $answers */
        public function __construct(private array $answers) {}

        public function reserve(string $operationId, string $accountRef, int $amountMinor, string $purpose, int $leaseSeconds): ReservationAnswer
        {
            $this->calls[] = $operationId;

            return array_shift($this->answers) ?? ReservationAnswer::unknown('no_answer');
        }
    };
    app()->instance(CommerceReservations::class, $double);

    return $double;
}

function runIntentIn(string $schoolId, callable $operation): mixed
{
    return app(TenantContext::class)->runFor(new TenantKey('school', $schoolId), $operation);
}

afterEach(fn () => app(TenantContext::class)->clear());

it('commits the intent before commerce is asked, with a fresh operation id and pending state', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce();

    $intent = runIntentIn($school->id, fn (): AiRunIntent => app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000, consentRef: 'consent:1', dataRef: 'data:1'));

    expect($intent->state)->toBe(AiRunIntent::PENDING)
        ->and($intent->operation_id)->toBeString()->not->toBe('')
        ->and($intent->consent_ref)->toBe('consent:1')
        ->and($commerce->calls)->toBe([]);
});

it('persists a reservation and keeps only its id', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::reserved('01920000-0000-7000-8000-000000000001', '2026-10-15T12:15:00Z'));

    $intent = runIntentIn($school->id, function () use ($school): AiRunIntent {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);

        return app(ReserveRunIntent::class)->execute($school->id, $intent->id);
    });

    expect($intent->state)->toBe(AiRunIntent::RESERVED)
        ->and($intent->reservation_id)->toBe('01920000-0000-7000-8000-000000000001')
        ->and($commerce->calls)->toBe([$intent->operation_id]);
});

it('records a rejection with the commerce reason and does not ask again', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::rejected('commerce.insufficient_credits'));

    $intent = runIntentIn($school->id, function () use ($school): AiRunIntent {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        app(ReserveRunIntent::class)->execute($school->id, $intent->id);

        return app(ReserveRunIntent::class)->execute($school->id, $intent->id);
    });

    expect($intent->state)->toBe(AiRunIntent::REJECTED)
        ->and($intent->reason)->toBe('commerce.insufficient_credits')
        ->and($commerce->calls)->toHaveCount(1);
});

it('keeps an unknown answer durable and retries with the same operation id', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(ReservationAnswer::unknown('wire:timeout'), ReservationAnswer::reserved('01920000-0000-7000-8000-000000000002', '2026-10-15T12:15:00Z'));

    [$first, $second] = runIntentIn($school->id, function () use ($school): array {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);

        return [app(ReserveRunIntent::class)->execute($school->id, $intent->id), app(ReserveRunIntent::class)->execute($school->id, $intent->id)];
    });

    expect($first->state)->toBe(AiRunIntent::UNKNOWN)
        ->and($second->state)->toBe(AiRunIntent::RESERVED)
        ->and($second->attempts)->toBe(2)
        ->and($commerce->calls)->toBe([$first->operation_id, $first->operation_id]);
});

it('refuses to call commerce inside a local transaction', function (): void {
    $school = SchoolRef::create();
    runIntentCommerce();

    runIntentIn($school->id, function () use ($school): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        expect(fn () => DB::transaction(fn () => app(ReserveRunIntent::class)->execute($school->id, $intent->id)))->toThrow(LogicException::class);
    });
});

it('enforces the state domain and a reservation id on reserved rows in the schema', function (): void {
    $school = SchoolRef::create();

    runIntentIn($school->id, function () use ($school): void {
        $intent = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        expect(fn () => DB::transaction(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($intent->id)->update(['state' => 'reserved'])))->toThrow(QueryException::class)
            ->and(fn () => DB::transaction(fn () => AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($intent->id)->update(['state' => 'spent'])))->toThrow(QueryException::class);
    });
});

it('reconciles stale unknown intents with the same operation id and hands over to an operator after the attempt cap', function (): void {
    $school = SchoolRef::create();
    $commerce = runIntentCommerce(
        ReservationAnswer::unknown('wire:timeout'),
        ReservationAnswer::reserved('01920000-0000-7000-8000-000000000003', '2026-10-15T12:15:00Z'),
    );

    runIntentIn($school->id, function () use ($school, $commerce): void {
        $healed = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-1', 10_000);
        app(ReserveRunIntent::class)->execute($school->id, $healed->id);
        $stuck = app(RecordRunIntent::class)->execute($school->id, 'tutor', 'acct-2', 10_000);
        AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($stuck->id)->update(['state' => AiRunIntent::UNKNOWN, 'attempts' => ReconcileRunIntents::MAX_ATTEMPTS]);

        $this->travel(ReconcileRunIntents::STALE_SECONDS + 1)->seconds();
        $report = app(ReconcileRunIntents::class)->execute($school->id);

        $healed = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($healed->id)->firstOrFail();
        $stuck = AiRunIntent::query()->where('ai_run_intents.school_id', $school->id)->whereKey($stuck->id)->firstOrFail();
        expect($report)->toBe(['retried' => 1, 'operator_needed' => 1])
            ->and($healed->state)->toBe(AiRunIntent::RESERVED)
            ->and($commerce->calls)->toBe([$healed->operation_id, $healed->operation_id])
            ->and($stuck->reason)->toBe('operator_needed')
            ->and(app(ReconcileRunIntents::class)->execute($school->id))->toBe(['retried' => 0, 'operator_needed' => 0]);
    });
});
