<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Lifecycle\RetentionHoldLookupFailed;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Support\Facades\DB;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Messenger\Infrastructure\Clients\Moderation\HttpActiveComplaintReader;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;

/** Moderation consumer adapters against the moderation contract double (component result, not integration). */
function messengerModerationContracts(): string
{
    for ($dir = __DIR__; $dir !== dirname($dir); $dir = dirname($dir)) {
        if (is_dir($dir.'/contracts/_shared') && is_dir($dir.'/contracts/moderation')) {
            return $dir.'/contracts';
        }
    }
    throw new RuntimeException('contracts/ not found above the test');
}

beforeEach(function (): void {
    $this->previousDatabase = DB::getFacadeRoot();
    // Component fixture only; the owning boundary uses real PG transactions.
    $this->database = new class
    {
        public int $level = 0;

        public function transactionLevel(): int
        {
            return $this->level;
        }

        public function getConnections(): array
        {
            return [];
        }
    };
    DB::swap($this->database);
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->catalog = new ContractCatalog(messengerModerationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'moderation', 'community',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/msg-mod-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->client = new WireClient($this->catalog, $this->double->endpoint());
    $this->scopes = [];
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $this->scopes[] = $schoolId;

        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose,
        ]);
    };
});

afterEach(function (): void {
    $this->double->stop();
    if ($this->previousDatabase === null) {
        DB::clearResolvedInstance('db');
    } else {
        DB::swap($this->previousDatabase);
    }
});

function messengerVerdict(string $verdict, array $extra = []): array
{
    return ['result' => $extra + ['prescreen_id' => '01920000-0000-7000-8000-0000000000d1', 'verdict' => $verdict, 'status' => 'active',
        'complete' => $verdict !== 'held', 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1,
        'held_id' => $verdict === 'held' ? '01920000-0000-7000-8000-0000000000e1' : null, 'reasons' => []]];
}

function messengerPrescreenRequest(): array
{
    return ['school_id' => '01920000-0000-7000-8000-0000000000a1', 'surface' => 'school_messenger', 'content_ref' => 'msg-1', 'body' => 'Hi all',
        'age_band' => 'teen', 'minor_surface' => true, 'request_id' => 'req-1', 'subject_type' => 'chatom_message'];
}

it('maps the required prescreen verdict to the gate states and fails closed on outage and timeout', function (): void {
    $gate = new HttpPrescreenGate($this->client, $this->context);
    $request = messengerPrescreenRequest();
    $case = '01920000-0000-7000-8000-0000000000d1';
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('allowed', ['content_out' => 'Hi *'])]]);
    expect($gate->screen($request))->toBe(['state' => 'published', 'case_id' => $case, 'reasons' => [], 'published_body' => 'Hi *', 'request_id' => 'req-1'])
        ->and($this->scopes)->toBe(['01920000-0000-7000-8000-0000000000a1']);
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('allowed')]]);
    expect($gate->screen($request))->toBe(['state' => 'published', 'case_id' => $case, 'reasons' => [], 'published_body' => 'Hi all', 'request_id' => 'req-1']);
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('held')]]);
    expect($gate->screen($request))->toBe(['state' => 'held', 'case_id' => $case, 'reasons' => [], 'request_id' => 'req-1']);
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('rejected')]]);
    expect($gate->screen($request))->toBe(['state' => 'rejected', 'case_id' => $case, 'reasons' => [], 'request_id' => 'req-1']);

    foreach (['unavailable', 'timeout', 'stale', 'reject', 'not_found'] as $scenario) {
        $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => $scenario]]);
        expect(fn () => $gate->screen($request))->toThrow(CapabilityUnavailable::class);
    }
});

it('denies a successful prescreen response without current revision and policy authority', function (string $verdict, array $extra): void {
    $response = messengerVerdict($verdict, $extra);
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => $response]]);
    $request = messengerPrescreenRequest();
    $wire = $this->client->call(HttpPrescreenGate::OPERATION, [
        'owner' => 'community', 'object_type' => 'chatom_message', 'object_id' => 'req-1', 'object_revision' => 1, 'policy_version' => 1,
        'content_hash' => hash('sha256', 'Hi all'), 'snapshot' => ['body' => 'Hi all'],
        'age_band' => 'teen', 'surface' => 'school_messenger', 'minor_surface' => true, 'school_id' => $request['school_id'],
    ], ($this->context)('prescreen.request', $request['school_id']));
    expect($wire->ok())->toBeTrue()->and($wire->data)->toBe($response);

    $gate = new HttpPrescreenGate($this->client, $this->context);
    expect(fn () => $gate->screen($request))->toThrow(CapabilityUnavailable::class, 'wire:invalid_verdict');
})->with([
    'stale allowed' => ['allowed', ['current' => false]],
    'stale held' => ['held', ['current' => false]],
    'stale rejected' => ['rejected', ['current' => false]],
    'revoked allowed' => ['allowed', ['status' => 'revoked']],
    'revoked held' => ['held', ['status' => 'revoked']],
    'revoked rejected' => ['rejected', ['status' => 'revoked']],
    'older allowed object' => ['allowed', ['object_revision' => 0]],
    'older held object' => ['held', ['object_revision' => 0]],
    'older rejected object' => ['rejected', ['object_revision' => 0]],
    'newer allowed object' => ['allowed', ['object_revision' => 2]],
    'newer held object' => ['held', ['object_revision' => 2]],
    'newer rejected object' => ['rejected', ['object_revision' => 2]],
    'noncurrent allowed policy' => ['allowed', ['policy_version' => 2, 'current' => false]],
    'noncurrent held policy' => ['held', ['policy_version' => 2, 'current' => false]],
    'noncurrent rejected policy' => ['rejected', ['policy_version' => 2, 'current' => false]],
    'incomplete allowed' => ['allowed', ['complete' => false]],
    'incomplete rejected' => ['rejected', ['complete' => false]],
    'complete held' => ['held', ['complete' => true]],
]);

it('denies a prescreen response outside the frozen verdict contract', function (string $field, mixed $value, bool $remove): void {
    $response = messengerVerdict('allowed');
    if ($remove) {
        unset($response['result'][$field]);
    } else {
        $response['result'][$field] = $value;
    }
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => $response]]);
    $gate = new HttpPrescreenGate($this->client, $this->context);
    expect(fn () => $gate->screen(messengerPrescreenRequest()))->toThrow(CapabilityUnavailable::class);
})->with([
    'unknown verdict' => ['verdict', 'unknown', false],
    'missing verdict' => ['verdict', null, true],
    'missing status' => ['status', null, true],
    'missing current' => ['current', null, true],
    'missing complete' => ['complete', null, true],
    'missing object revision' => ['object_revision', null, true],
    'missing policy version' => ['policy_version', null, true],
    'missing prescreen identity' => ['prescreen_id', null, true],
    'missing verdict revision' => ['revision', null, true],
    'nonboolean current' => ['current', 'true', false],
    'nonboolean complete' => ['complete', 1, false],
    'nonpositive policy' => ['policy_version', 0, false],
    'noninteger policy' => ['policy_version', '2', false],
]);

it('lets the owner choose its current policy for the immutable proposal and checks the exact held identity', function (): void {
    $history = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($history));
    $client = new WireClient($this->catalog, $this->double->endpoint(), [], new Client(['handler' => $stack]));
    $gate = new HttpPrescreenGate($client, $this->context);
    // Explicit response-contract fixture, not an approved production policy version.
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('allowed', ['policy_version' => 7])]]);
    expect($gate->screen(messengerPrescreenRequest())['state'])->toBe('published');
    $payload = json_decode((string) $history[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR)['payload'];
    expect($payload)->not->toHaveKey('policy_version')->and($payload['object_revision'])->toBe(1)
        ->and($payload['content_hash'])->toBe(hash('sha256', 'Hi all'));
    $id = '01920000-0000-7000-8000-0000000000d1';
    $this->double->plan(['moderation.prescreen.status' => ['scenario' => 'success', 'data' => messengerVerdict('held', ['policy_version' => 7])]]);
    $gate->assertCurrentHeld($id, messengerPrescreenRequest()['school_id']);
    $this->double->plan(['moderation.prescreen.status' => ['scenario' => 'success', 'data' => messengerVerdict('held', [
        'prescreen_id' => '01920000-0000-7000-8000-0000000000d2', 'policy_version' => 7])]]);
    expect(fn () => $gate->assertCurrentHeld($id, messengerPrescreenRequest()['school_id']))->toThrow(CapabilityUnavailable::class);
});

it('refuses moderation HTTP from transactions and refuses revised proposal inputs before IO', function (): void {
    $gate = new HttpPrescreenGate($this->client, $this->context);
    foreach ([1, 2] as $depth) {
        $this->database->level = $depth;
        foreach ([fn () => $gate->screen(messengerPrescreenRequest()), fn () => $gate->resolveHeld([]),
            fn () => $gate->assertCurrentHeld('01920000-0000-7000-8000-0000000000d1', null)] as $operation) {
            expect($operation)->toThrow(CapabilityUnavailable::class, 'owner_io_requires_no_transaction');
        }
    }
    $this->database->level = 0;
    expect(fn () => $gate->screen([...messengerPrescreenRequest(), 'object_revision' => 2]))
        ->toThrow(CapabilityUnavailable::class, 'immutable_proposal_revision_required');
    expect($this->scopes)->toBe([]);
});

it('denies a prescreen response without an owner result', function (array $data): void {
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => $data]]);
    $gate = new HttpPrescreenGate($this->client, $this->context);
    expect(fn () => $gate->screen(messengerPrescreenRequest()))->toThrow(CapabilityUnavailable::class);
})->with([
    'missing result' => [[]],
    'null result' => [['result' => null]],
    'empty result' => [['result' => []]],
]);

it('opens a held message report with the caller key and a duplicate answer keeps the same report', function (): void {
    $reports = new HttpHeldMessageReports($this->client, $this->context);
    $report = '01920000-0000-7000-8000-0000000000f1';
    $key = implode('-', ['2d711642', 'b726', '8044', '8162', '7ca9fbac32f5']);
    foreach (['success', 'duplicate'] as $scenario) {
        $this->double->plan([HttpHeldMessageReports::OPERATION => ['scenario' => $scenario, 'data' => ['result' => $report]]]);
        expect($reports->open('01920000-0000-7000-8000-0000000000a1', '01920000-0000-7000-8000-0000000000b1', $key))->toBe($report);
    }
    $this->double->plan([HttpHeldMessageReports::OPERATION => ['scenario' => 'reject']]);
    expect(fn () => $reports->open('01920000-0000-7000-8000-0000000000a1', '01920000-0000-7000-8000-0000000000b1', $key))->toThrow(CapabilityUnavailable::class);
});

it('turns any active complaint lookup failure into a failed retention hold lookup', function (): void {
    $tenant = new class implements TenantContext
    {
        public function key(): TenantKey
        {
            return new TenantKey('school', '01920000-0000-7000-8000-0000000000a1');
        }

        public function isPlatform(): bool
        {
            return false;
        }

        public function assertKey(TenantKey $key): void {}

        public function runFor(TenantKey $key, callable $operation): mixed
        {
            return $operation();
        }

        public function clear(): void {}
    };
    $reader = new HttpActiveComplaintReader($this->client, $this->context, $tenant);
    foreach ([true, false] as $active) {
        $this->double->plan([HttpActiveComplaintReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'active' => $active, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null,
        ]]]]);
        expect($reader->isActive('01920000-0000-7000-8000-0000000000f1'))->toBe($active);
    }
    expect($this->scopes)->toBe(array_fill(0, 2, '01920000-0000-7000-8000-0000000000a1'));

    foreach ([null, 'true'] as $active) {
        $this->double->plan([HttpActiveComplaintReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'active' => $active, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null,
        ]]]]);
        expect(fn () => $reader->isActive('01920000-0000-7000-8000-0000000000f1'))->toThrow(RetentionHoldLookupFailed::class);
    }

    foreach (['unavailable', 'timeout'] as $scenario) {
        $this->double->plan([HttpActiveComplaintReader::OPERATION => ['scenario' => $scenario]]);
        expect(fn () => $reader->isActive('01920000-0000-7000-8000-0000000000f1'))->toThrow(RetentionHoldLookupFailed::class);
    }
});
