<?php

declare(strict_types=1);

use AiCore\Infrastructure\Clients\Commerce\HttpCommerceReservations;
use Composer\Autoload\ClassLoader;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** C4.2 U2: the ai consumer of commerce.reservations.reserve against the owner contract double (real wire kernel). */
function aiCommerceContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/commerce')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(aiCommerceContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'commerce', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/ai-commerce-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->reservations = new HttpCommerceReservations(new WireClient($this->catalog, $this->double->endpoint()));
});

afterEach(function (): void {
    $this->double->stop();
});

$reserve = fn (HttpCommerceReservations $r, string $op = '01920000-0000-7000-8000-0000000000a1') => $r->reserve($op, 'acct-1', 10_000, 'ai.run:tutor', 900);

it('maps a reservation into the answer with the owner reservation id', function () use ($reserve): void {
    $this->double->plan([HttpCommerceReservations::OPERATION => ['scenario' => 'success']]);

    $answer = $reserve($this->reservations);

    expect($answer->outcome)->toBe('reserved')->and($answer->reservationId)->toBeString()->not->toBe('');
});

it('treats a decided refusal as rejected and transport uncertainty as unknown', function () use ($reserve): void {
    $this->double->plan([HttpCommerceReservations::OPERATION => ['scenario' => 'reject']]);
    expect($reserve($this->reservations)->outcome)->toBe('rejected');

    $this->double->plan([HttpCommerceReservations::OPERATION => ['scenario' => 'unavailable']]);
    expect($reserve($this->reservations, '01920000-0000-7000-8000-0000000000a2')->outcome)->toBe('unknown');

    // A client that gives up before the owner answers (the double sleeps 3 s): the reserve may have been applied.
    $impatient = new HttpCommerceReservations(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.4, 'sensitive' => 0.4]));
    $this->double->plan([HttpCommerceReservations::OPERATION => ['scenario' => 'timeout']]);
    expect($reserve($impatient, '01920000-0000-7000-8000-0000000000a3')->outcome)->toBe('unknown');
});

it('returns the same reservation for a duplicate delivery of one operation', function () use ($reserve): void {
    $this->double->plan([HttpCommerceReservations::OPERATION => ['scenario' => 'duplicate']]);

    $first = $reserve($this->reservations, '01920000-0000-7000-8000-0000000000a4');
    $second = $reserve($this->reservations, '01920000-0000-7000-8000-0000000000a4');

    expect($second->outcome)->toBe($first->outcome);
    if ($first->outcome === 'reserved') {
        expect($second->reservationId)->toBe($first->reservationId);
    }
});

it('accepts capture and release only with the expected reservation and terminal state', function (string $action, string $state): void {
    $id = '01920000-0000-7000-8000-000000000001';
    $op = '01920000-0000-7000-8000-0000000000b1';
    $this->double->plan(['commerce.reservations.'.$action => ['scenario' => 'success', 'data' => ['result' => ['reservation_id' => $id, 'state' => $state]]]]);
    $answer = $action === 'capture' ? $this->reservations->capture($op, $id, 15000) : $this->reservations->release($op, $id);
    expect($answer->outcome)->toBe($state)->and($answer->reservationId)->toBe($id);
})->with([['capture', 'captured'], ['release', 'released']]);

it('keeps a schema-valid but wrong settlement state unknown and distinguishes refusal from timeout', function (): void {
    $id = '01920000-0000-7000-8000-000000000001';
    $this->double->plan(['commerce.reservations.capture' => ['scenario' => 'success', 'data' => ['result' => ['reservation_id' => $id, 'state' => 'reserved']]]]);
    expect($this->reservations->capture('01920000-0000-7000-8000-0000000000b2', $id, 15000)->outcome)->toBe('unknown');
    $this->double->plan(['commerce.reservations.capture' => ['scenario' => 'reject']]);
    expect($this->reservations->capture('01920000-0000-7000-8000-0000000000b3', $id, 15000)->outcome)->toBe('rejected');
    $impatient = new HttpCommerceReservations(new WireClient($this->catalog, $this->double->endpoint(), ['default' => 0.4, 'sensitive' => 0.4]));
    $this->double->plan(['commerce.reservations.capture' => ['scenario' => 'timeout']]);
    expect($impatient->capture('01920000-0000-7000-8000-0000000000b4', $id, 15000)->outcome)->toBe('unknown');
});

it('maps status only for the requested reservation and known owner states', function (string $state): void {
    $id = '01920000-0000-7000-8000-000000000001';
    $this->double->plan(['commerce.reservations.status' => ['scenario' => 'success', 'data' => ['result' => [
        'reservation_id' => $id, 'state' => $state, 'lease_expires_at' => '2026-10-15T18:00:00Z',
    ]]]]);
    expect($this->reservations->status($id)->outcome)->toBe($state === 'other' ? 'unknown' : $state);
})->with(['reserved', 'captured', 'released', 'expired', 'other']);

it('keeps unavailable or mismatched reservation status unknown', function (): void {
    $id = '01920000-0000-7000-8000-000000000001';
    $this->double->plan(['commerce.reservations.status' => ['scenario' => 'unavailable']]);
    expect($this->reservations->status($id)->outcome)->toBe('unknown');
    $this->double->plan(['commerce.reservations.status' => ['scenario' => 'success', 'data' => ['result' => [
        'reservation_id' => '01920000-0000-7000-8000-000000000002', 'state' => 'captured', 'lease_expires_at' => '2026-10-15T18:00:00Z',
    ]]]]);
    expect($this->reservations->status($id)->outcome)->toBe('unknown');
});
