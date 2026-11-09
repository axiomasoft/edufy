<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Infrastructure\Clients\Moderation\HttpPrescreenPort;

/** Consumer contract proof: current active holds are recoverable; only complete terminal verdicts count. */
const GOV_PRESCREEN_ID = '01920000-0000-7000-8000-0000000007a1';
const GOV_HELD_ID = '01920000-0000-7000-8000-0000000007b1';

function governmentModerationContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/moderation')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

/** @return array<string, mixed> */
function govPrescreen(array $over = []): array
{
    return ['result' => [...['prescreen_id' => GOV_PRESCREEN_ID, 'verdict' => 'allowed', 'status' => 'active', 'complete' => true, 'current' => true,
        'object_revision' => 0, 'policy_version' => 1, 'revision' => 1, 'held_id' => null, 'reasons' => []], ...$over]];
}

beforeEach(function (): void {
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog(governmentModerationContracts());
    $this->double = (new DoubleServer($catalog->contractsDir, 'moderation', 'government',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/government-moderation-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->port = new HttpPrescreenPort(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => $purpose]));
    $this->subject = ['id' => '01920000-0000-7000-8000-0000000007c1', 'basis_revision' => 0,
        'content' => ['kind' => 'profile_field', 'text' => 'Order 12'], 'media' => []];
});

afterEach(function (): void {
    $this->double->stop();
});

it('retains current human hold identifiers without completing the prescreen', function (bool $complete): void {
    $this->double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => govPrescreen(['verdict' => 'held', 'held_id' => GOV_HELD_ID, 'complete' => $complete])]]);

    expect($this->port->start($this->subject))->toBe(['verdict' => 'hold', 'request_id' => GOV_PRESCREEN_ID, 'reasons' => [], 'case_id' => GOV_HELD_ID]);
})->with([false, true]);

it('maps complete current terminal verdicts', function (string $wire, string $local): void {
    $this->double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => govPrescreen(['verdict' => $wire])]]);

    expect($this->port->start($this->subject))->toBe(['verdict' => $local, 'request_id' => GOV_PRESCREEN_ID, 'reasons' => []]);
})->with([['allowed', 'allow'], ['rejected', 'reject']]);

it('uses the owner basis revision and refuses a verdict for another snapshot revision', function (): void {
    $this->subject['basis_revision'] = 2;
    $this->double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => govPrescreen(['object_revision' => 2])]]);
    expect($this->port->start($this->subject)['verdict'])->toBe('allow');

    $this->double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => govPrescreen()]]);
    expect(fn () => $this->port->start($this->subject))->toThrow(CapabilityUnavailable::class);
});

it('refuses a missing or invalid owner basis revision', function (mixed $revision): void {
    $this->subject['basis_revision'] = $revision;

    expect(fn () => $this->port->start($this->subject))->toThrow(CapabilityUnavailable::class);
})->with([null, -1, '1']);

it('fails closed on an incomplete, stale or revoked verdict', function (array $over): void {
    $this->double->plan(['moderation.prescreen.request' => ['scenario' => 'success', 'data' => govPrescreen($over)]]);

    expect(fn () => $this->port->start($this->subject))->toThrow(CapabilityUnavailable::class);
})->with([
    'incomplete' => [['complete' => false]],
    'not current' => [['current' => false]],
    'revoked' => [['status' => 'revoked']],
    'wrong object revision' => [['object_revision' => 1]],
    'incomplete reject' => [['verdict' => 'rejected', 'complete' => false]],
    'stale hold' => [['verdict' => 'held', 'complete' => false, 'held_id' => GOV_HELD_ID, 'current' => false]],
    'inactive hold' => [['verdict' => 'held', 'complete' => false, 'held_id' => GOV_HELD_ID, 'status' => 'revoked']],
    'missing held ID' => [['verdict' => 'held', 'complete' => false]],
    'empty held ID' => [['verdict' => 'held', 'complete' => false, 'held_id' => '']],
    'malformed held ID' => [['verdict' => 'held', 'complete' => false, 'held_id' => 'case-1']],
    'complete hold missing ID' => [['verdict' => 'held']],
    'empty prescreen ID' => [['verdict' => 'held', 'complete' => false, 'held_id' => GOV_HELD_ID, 'prescreen_id' => '']],
]);

it('fails closed when moderation does not answer', function (string $scenario, array $extra): void {
    $this->double->plan(['moderation.prescreen.request' => ['scenario' => $scenario, ...$extra]]);

    expect(fn () => $this->port->start($this->subject))->toThrow(CapabilityUnavailable::class);
})->with([
    'unavailable' => ['unavailable', []],
    'timeout' => ['timeout', ['delay_ms' => 900]],
]);
