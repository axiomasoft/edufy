<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use SchoolOrg\Application\Ports\Government\TerritorySelection;
use SchoolOrg\Infrastructure\Clients\Government\HttpTerritoryReader;

/*
 * A5.1 consumer contract test: the real HTTP adapter → Edufy\Wire client → php -S ContractDouble of the government owner
 * contract (owner request/response schemas enforced by the double). Six scenarios: success, reject, unavailable,
 * timeout, stale, duplicate.
 */

function territoryContractsDir(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/government')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(territoryContractsDir());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'government', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/schoolorg-territory-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->correlation = CallContext::uuid();
    $this->reader = fn (array $budget = []): HttpTerritoryReader => new HttpTerritoryReader(
        new WireClient($this->catalog, $this->double->endpoint(), $budget),
        fn (): CallContext => new CallContext(CallContext::uuid(), $this->correlation,
            ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select']),
    );
});

afterEach(function (): void {
    $this->double->stop();
});

it('maps the owner answer into the consumer DTO (success) and an absent pair into null', function (): void {
    $this->double->plan([HttpTerritoryReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
        'country_id' => '01920000-0000-7000-8000-0000000000c1', 'region_id' => '01920000-0000-7000-8000-0000000000r1',
        'country_code' => 'RU', 'region_code' => 'RU-MOW']]]]);
    $pair = ($this->reader)()->activePair('RU', 'RU-MOW');
    expect($pair)->toBeInstanceOf(TerritorySelection::class)
        ->and($pair->countryCode)->toBe('RU')->and($pair->regionId)->toBe('01920000-0000-7000-8000-0000000000r1');

    $this->double->plan([HttpTerritoryReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => null]]]);
    expect(($this->reader)()->activePair('RU', 'XX'))->toBeNull();
});

it('fails closed with the wire code for reject, unavailable, stale and timeout', function (string $scenario, string $reason, array $budget): void {
    $this->double->plan([HttpTerritoryReader::OPERATION => ['scenario' => $scenario, 'delay_ms' => 900]]);
    try {
        ($this->reader)($budget)->activePair('RU', 'RU-MOW');
        $this->fail('expected CapabilityUnavailable');
    } catch (CapabilityUnavailable $e) {
        expect($e->owner)->toBe('government')->and($e->reason)->toBe($reason);
    }
})->with([
    'reject' => ['reject', 'wire:invalid:not_applied', []],
    'unavailable' => ['unavailable', 'wire:unavailable:not_applied', []],
    'stale' => ['stale', 'wire:stale_revision:not_applied', []],
    'timeout' => ['timeout', 'wire:timeout:unknown', ['default' => 0.3]],
]);

it('reads are repeatable: duplicate calls get identical answers under fresh operation ids', function (): void {
    $this->double->plan([HttpTerritoryReader::OPERATION => ['scenario' => 'duplicate', 'data' => ['result' => [
        'country_id' => '01920000-0000-7000-8000-0000000000c1', 'region_id' => '01920000-0000-7000-8000-0000000000c2',
        'country_code' => 'KZ', 'region_code' => 'KZ-ALA']]]]);
    $reader = ($this->reader)();
    expect($reader->activePair('KZ', 'KZ-ALA'))->toEqual($reader->activePair('KZ', 'KZ-ALA'));
});

it('a consumer payload that drifts from the owner schema is refused before sending', function (): void {
    $client = new WireClient($this->catalog, $this->double->endpoint());
    $result = $client->call(HttpTerritoryReader::OPERATION, ['country_code' => 'RU'],
        new CallContext(CallContext::uuid(), $this->correlation, ['type' => 'platform', 'owner' => 'government', 'id' => null, 'purpose' => 'school.territory.select']));
    expect($result->ok())->toBeFalse()->and($result->httpStatus)->toBeNull()->and($result->details[0]['reason'])->toStartWith('schema.');
});
