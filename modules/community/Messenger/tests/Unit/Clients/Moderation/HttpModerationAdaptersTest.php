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
use Messenger\Infrastructure\Clients\Moderation\HttpActiveComplaintReader;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;

/** C5.1 consumer adapters against the moderation contract double (component result, not integration). */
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
});

function messengerVerdict(string $verdict, array $extra = []): array
{
    return ['result' => $extra + ['prescreen_id' => '01920000-0000-7000-8000-0000000000d1', 'verdict' => $verdict, 'status' => 'active',
        'complete' => $verdict !== 'held', 'current' => true, 'object_revision' => 1, 'policy_version' => 1, 'revision' => 1,
        'held_id' => $verdict === 'held' ? '01920000-0000-7000-8000-0000000000e1' : null, 'reasons' => []]];
}

it('maps the required prescreen verdict to the gate states and fails closed on outage and timeout', function (): void {
    $gate = new HttpPrescreenGate($this->client, $this->context);
    $request = ['school_id' => '01920000-0000-7000-8000-0000000000a1', 'surface' => 'school_messenger', 'content_ref' => 'msg-1', 'body' => 'Hi all',
        'age_band' => 'teen', 'minor_surface' => true, 'request_id' => 'req-1', 'subject_type' => 'chatom_message'];
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('allowed', ['content_out' => 'Hi *'])]]);
    expect($gate->screen($request))->toBe(['state' => 'published', 'published_body' => 'Hi *', 'request_id' => 'req-1', 'reasons' => []])
        ->and($this->scopes)->toBe(['01920000-0000-7000-8000-0000000000a1']);
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('held')]]);
    expect($gate->screen($request)['state'])->toBe('held');
    $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => 'success', 'data' => messengerVerdict('rejected')]]);
    expect($gate->screen($request)['state'])->toBe('rejected');

    foreach (['unavailable', 'timeout', 'stale'] as $scenario) {
        $this->double->plan([HttpPrescreenGate::OPERATION => ['scenario' => $scenario]]);
        expect(fn () => $gate->screen($request))->toThrow(CapabilityUnavailable::class);
    }
});

it('opens a held message report with the caller key and a duplicate answer keeps the same report', function (): void {
    $reports = new HttpHeldMessageReports($this->client, $this->context);
    $report = '01920000-0000-7000-8000-0000000000f1';
    $key = '2d711642-b726-8044-8162-7ca9fbac32f5';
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
    $this->double->plan([HttpActiveComplaintReader::OPERATION => ['scenario' => 'success', 'data' => ['result' => true]]]);
    expect($reader->isActive('01920000-0000-7000-8000-0000000000f1'))->toBeTrue()
        ->and($this->scopes)->toBe(['01920000-0000-7000-8000-0000000000a1']);

    foreach (['unavailable', 'timeout'] as $scenario) {
        $this->double->plan([HttpActiveComplaintReader::OPERATION => ['scenario' => $scenario]]);
        expect(fn () => $reader->isActive('01920000-0000-7000-8000-0000000000f1'))->toThrow(RetentionHoldLookupFailed::class);
    }
});
