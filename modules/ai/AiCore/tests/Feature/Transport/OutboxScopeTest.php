<?php

declare(strict_types=1);

use AiCore\Domain\Events\CrisisDetected;
use AiCore\Tests\Support\CommittedRunDatabase;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\CarrierScope;
use Edufy\Outbox\Relay;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedRunDatabase::class);

/** Technical boundary witness only: capture the real relay binding before integration IO, retaining every guard hook. */
function observedPublicationScope(TenantKey $origin): ?string
{
    $tenant = app(TenantContext::class);
    $eventId = $tenant->runFor($origin, function () use ($tenant): string {
        return DB::transaction(function () use ($tenant): string {
            $event = new CrisisDetected($tenant, app(EventRegistry::class), [
                'crisis_event_id' => (string) Str::uuid7(), 'student_id' => (string) Str::uuid7(),
            ]);
            app(EventBus::class)->publish($event);

            return $event->eventId;
        });
    });
    $connection = DB::connection();
    $property = new ReflectionProperty($connection, 'beforeExecutingCallbacks');
    $previous = $property->getValue($connection);
    $captured = [];
    $connection->beforeExecuting(function (string $sql, array $bindings) use (&$captured, $eventId): void {
        if ($sql === Relay::APPEND_SQL && ($bindings[1] ?? null) === $eventId) {
            $captured[] = [$bindings[11], $bindings[12] ?? null];
            throw new RuntimeException('scope-boundary-captured');
        }
    });
    $fault = null;
    try {
        // Publication must use the committed origin, never whichever context the worker currently happens to have.
        $tenant->runFor(new TenantKey('school', (string) Str::uuid7()), fn () => app(Relay::class)->publishPending());
    } catch (RuntimeException $error) {
        $fault = $error;
    } finally {
        $property->setValue($connection, $previous);
    }
    expect($fault?->getMessage())->toBe('scope-boundary-captured')->and($captured)->toHaveCount(1);
    expect($captured[0][1])->toBe($origin->isPlatform());

    return $captured[0][0];
}

it('preserves the committed school scope through the shared writer and relay boundary', function (): void {
    $school = (string) Str::uuid7();
    expect(observedPublicationScope(new TenantKey('school', $school)))->toBe($school);
});

it('preserves an explicitly published platform scope when the worker has another context', function (): void {
    expect(observedPublicationScope(TenantKey::platform()))->toBeNull();
});

it('retains legacy and unsupported origins without publishing them as platform', function (): void {
    $ids = [];
    foreach ([[], CarrierScope::columns(new TenantKey('club', (string) Str::uuid7())), ['origin_scope_type' => 'school', 'origin_scope_id' => null]] as $scope) {
        $id = (string) Str::uuid7();
        $ids[] = $id;
        DB::table('carrier_outbox')->insert($scope + [
            'id' => $id, 'name' => 'aicore.crisis.detected', 'schema_version' => 1, 'owner_module' => 'aicore',
            'actor_type' => 'system', 'payload' => '{}', 'occurred_at' => now(), 'next_attempt_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    expect(app(Relay::class)->publishPending())->toBe(0);
    foreach ($ids as $id) {
        $row = DB::table('carrier_outbox')->where('id', $id)->sole();
        expect($row->status)->toBe('dead')->and($row->last_error)->toBe('origin_scope_unavailable')
            ->and($row->relayed_at)->toBeNull()->and($row->payload)->toBe('{}');
    }
});

it('refuses rollback that would discard an unpublished origin', function (): void {
    $school = (string) Str::uuid7();
    app(TenantContext::class)->runFor(new TenantKey('school', $school), fn () => DB::transaction(fn () => app(EventBus::class)->publish(
        new CrisisDetected(app(TenantContext::class), app(EventRegistry::class), ['crisis_event_id' => (string) Str::uuid7(), 'student_id' => (string) Str::uuid7()]),
    )));
    $migration = require dirname(__DIR__, 6).'/packages/outbox/database/migrations/2026_10_16_100000_preserve_carrier_origin_scope.php';
    expect(fn () => $migration->down())->toThrow(LogicException::class, 'Cannot discard origin scope');
    expect(DB::table('carrier_outbox')->sole()->origin_scope_id)->toBe($school);
});
