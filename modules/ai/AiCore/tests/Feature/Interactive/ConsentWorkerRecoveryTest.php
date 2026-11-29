<?php

declare(strict_types=1);

use AiCore\Application\Interactive\Consent\ApplyBiometricConsentRevocations;
use AiCore\Application\Interactive\Consent\ConsentRevocationLease;
use AiCore\Application\Ports\School\SchoolMembershipReader;
use AiCore\Tests\Support\InteractiveWorld;
use AiCore\Tests\Support\LocalAuditRow;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(ServiceTestCase::class, CommittedDatabase::class);

require_once __DIR__.'/../../Support/biometric-fixtures.php';

beforeEach(function (): void {
    InteractiveWorld::bind();
    config(['database.connections.consent_successor' => DB::connection()->getConfig()]);
});

function takeOverExpiredConsentLease(ConsentRevocationLease $lease): string
{
    return DB::usingConnection('consent_successor', function () use ($lease): string {
        // Age both timestamps so the simulated crash still satisfies the table constraint.
        DB::table('ai_consent_worker_leases')->where('lease_key', ConsentRevocationLease::DEFAULT_KEY)->update([
            'heartbeat_at' => DB::raw("clock_timestamp() - interval '31 seconds'"),
            'lease_expires_at' => DB::raw("clock_timestamp() - interval '1 second'"),
        ]);

        return $lease->acquire(ownerLabel: 'successor');
    });
}

it('preserves the active token when another connection or either command contends', function (): void {
    $lease = new ConsentRevocationLease;
    $token = $lease->acquire();
    $message = 'Biometric consent worker lease is already held by another active owner.';
    $intent = biometricIntent(biometricEvent((string) Str::uuid7()), 'submitting');

    expect(fn () => DB::usingConnection('consent_successor', fn () => $lease->acquire()))
        ->toThrow(RuntimeException::class, $message);
    $this->artisan('ai:consents:apply')->expectsOutput($message)->assertFailed();
    $this->artisan('ai:consents:reconcile', ['--id' => [$intent], '--reason' => 'Check owner'])
        ->expectsOutput($message)->assertFailed();
    expect($lease->isHeldBy($token))->toBeTrue()
        ->and($lease->renew($token))->toBeTrue();
});

it('fences stale heartbeats, carrier writes and release after crash recovery', function (): void {
    $lease = new ConsentRevocationLease;
    $tokenA = $lease->acquire();
    $id = biometricIntent(biometricEvent((string) Str::uuid7()));
    $intent = DB::table('carrier_intents')->where('id', $id);

    $tokenB = takeOverExpiredConsentLease($lease);
    expect($tokenB)->not->toBe($tokenA)
        ->and($lease->renew($tokenA))->toBeFalse()
        ->and($lease->applyFence(clone $intent, $tokenA)->update(['state' => 'submitting']))->toBe(0)
        ->and($intent->value('state'))->toBe('pending')
        ->and($lease->release($tokenA))->toBeFalse()
        ->and($lease->isHeldBy($tokenB))->toBeTrue()
        ->and($lease->applyFence(clone $intent, $tokenB)->update(['state' => 'submitting']))->toBe(1)
        ->and($lease->release($tokenB))->toBeTrue();
});

it('reads the owner without a transaction or advisory locks', function (string $command): void {
    $student = (string) Str::uuid7();
    $applying = $command === 'apply';
    $id = biometricIntent(biometricEvent($student), $applying ? 'pending' : 'submitting');
    $observed = [];
    $reader = Mockery::mock(SchoolMembershipReader::class);
    $reader->shouldReceive('schoolIds')->once()->with($student)->andReturnUsing(function () use (&$observed): array {
        $observed = [
            DB::transactionLevel(),
            (int) DB::scalar("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()"),
            DB::table('ai_consent_worker_leases')->where('lease_key', ConsentRevocationLease::DEFAULT_KEY)->value('owner_label'),
        ];

        return [];
    });
    app()->instance(SchoolMembershipReader::class, $reader);

    $options = $applying ? [] : ['--id' => [$id], '--reason' => 'Recovery check', '--operator' => 'oncall'];
    $this->artisan('ai:consents:'.$command, $options)->assertSuccessful();

    expect($observed)->toBe([0, 0, $applying ? 'apply:console' : 'reconcile:oncall'])
        ->and(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('confirmed');
})->with(['apply', 'reconcile']);

it('stops a superseded worker after either outcome of the owner read', function (string $command, bool $ownerFails): void {
    $applying = $command === 'apply';
    $student = (string) Str::uuid7();
    $id = biometricIntent(biometricEvent($student), $applying ? 'pending' : 'submitting');
    $lease = new ConsentRevocationLease;
    $successor = null;

    $reader = Mockery::mock(SchoolMembershipReader::class);
    $reader->shouldReceive('schoolIds')->once()->with($student)->andReturnUsing(function () use ($lease, &$successor, $ownerFails): array {
        $successor = takeOverExpiredConsentLease($lease);
        if ($ownerFails) {
            throw new RuntimeException('Owner unavailable.');
        }

        return [];
    });
    app()->instance(SchoolMembershipReader::class, $reader);

    $worker = app(ApplyBiometricConsentRevocations::class);
    expect(fn () => $applying ? $worker->execute() : $worker->reconcile([$id], 'Recover interrupted work'))
        ->toThrow(RuntimeException::class, 'Biometric consent worker lease expired or was taken over.');
    $auditExists = app(TenantContext::class)->runFor(TenantKey::platform(), fn () => LocalAuditRow::query()->where('object_id', $id)->exists());
    expect(DB::table('carrier_intents')->where('id', $id)->value('state'))->toBe('submitting')
        ->and($auditExists)->toBeFalse()
        ->and($lease->isHeldBy($successor))->toBeTrue();
})->with(['apply', 'reconcile'])->with([false, true]);
