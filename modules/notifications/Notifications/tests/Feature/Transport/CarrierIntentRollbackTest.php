<?php

declare(strict_types=1);

use Edufy\Outbox\DeferredIntent;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

function carrierIntentFenceMigration(): Migration
{
    // Exercise the installed package copy synchronized by tools/bin/test, never a separate source-only migration.
    $package = dirname((new ReflectionClass(DeferredIntent::class))->getFileName(), 2);

    return require $package.'/database/migrations/2026_10_10_100200_delivery_fence_carriers.php';
}

it('retains durable carrier custody and dedup facts before any rollback mutation', function (string $state): void {
    $id = (string) Str::uuid7();
    DB::table('carrier_intents')->insert([
        'id' => $id, 'event_id' => (string) Str::uuid7(), 'consumer_key' => 'notify.rollback_fixture',
        'kind' => 'technical.rollback_fixture', 'state' => $state, 'idempotency_key' => 'retained-reference', 'created_at' => now(),
    ]);
    $before = (array) DB::table('carrier_intents')->where('id', $id)->sole();
    expect(fn () => carrierIntentFenceMigration()->down())->toThrow(LogicException::class, 'durable carrier intents');
    expect((array) DB::table('carrier_intents')->where('id', $id)->sole())->toBe($before)
        ->and(Schema::hasColumn('carrier_outbox', 'aggregate_revision'))->toBeTrue()
        ->and(Schema::hasColumn('carrier_inbox', 'disposition'))->toBeTrue();
})->with(['pending', 'submitting', 'uncertain', 'confirmed', 'failed']);

it('allows the real fence migration round trip on an empty owning carrier', function (): void {
    expect(DB::table('carrier_intents')->count())->toBe(0);
    $migration = carrierIntentFenceMigration();
    $migration->down();
    expect(Schema::hasTable('carrier_intents'))->toBeFalse()->and(Schema::hasColumn('carrier_outbox', 'aggregate_revision'))->toBeFalse();
    $migration->up();
    expect(Schema::hasTable('carrier_intents'))->toBeTrue()->and(DB::table('carrier_intents')->count())->toBe(0)
        ->and(Schema::hasColumn('carrier_outbox', 'aggregate_revision'))->toBeTrue()
        ->and(Schema::hasColumn('carrier_inbox', 'disposition'))->toBeTrue();
});

it('serializes the empty check with ingress so schema rollback cannot discard a racing intent', function (): void {
    $connection = DB::connection();
    config()->set('database.connections.carrier_rollback_probe', $connection->getConfig());
    $probe = DB::connection('carrier_rollback_probe');
    $probe->statement("SET lock_timeout = '250ms'");
    $dispatcher = $connection->getEventDispatcher();
    $connection->setEventDispatcher(clone $dispatcher);
    $probed = $blocked = false;
    $connection->getEventDispatcher()->listen(QueryExecuted::class, function (QueryExecuted $query) use ($probe, &$probed, &$blocked): void {
        if ($probed || ! str_contains(strtolower($query->sql), 'select exists(') || ! str_contains($query->sql, '"carrier_intents"')) {
            return;
        }
        $probed = true;
        try {
            $probe->table('carrier_intents')->insert([
                'id' => (string) Str::uuid7(), 'event_id' => (string) Str::uuid7(), 'consumer_key' => 'notify.rollback_race',
                'kind' => 'technical.rollback_fixture', 'state' => 'pending', 'idempotency_key' => 'racing-reference', 'created_at' => now(),
            ]);
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) !== '55P03') {
                throw $error;
            }
            $blocked = true;
        }
    });
    try {
        carrierIntentFenceMigration()->down();
    } finally {
        $connection->setEventDispatcher($dispatcher);
        DB::purge('carrier_rollback_probe');
    }
    expect($probed)->toBeTrue()->and($blocked)->toBeTrue();
    carrierIntentFenceMigration()->up();
    expect(DB::table('carrier_intents')->count())->toBe(0);
});
