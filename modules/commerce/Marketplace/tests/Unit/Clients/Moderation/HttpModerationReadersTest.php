<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Foundation\Application;
use Marketplace\Application\Ports\Moderation\PrescreenPort;
use Marketplace\Infrastructure\Clients\Moderation\HttpListingReportStatus;
use Marketplace\Infrastructure\Clients\Moderation\HttpPrescreenPort;
use Marketplace\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;
use Marketplace\MarketplaceServiceProvider;

/** Consumer adapters against the moderation contract double (component result, not integration). */
function marketplaceModerationContracts(): string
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
    $this->catalog = new ContractCatalog(marketplaceModerationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'moderation', 'commerce',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/mkt-mod-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->exchanges = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->exchanges));
    $this->client = new WireClient($this->catalog, $this->double->endpoint(), budgets: ['default' => 0.2], http: new Client(['handler' => $stack]));
    $this->scopes = [];
    $this->context = function (string $purpose, ?string $schoolId): CallContext {
        $this->scopes[] = ['purpose' => $purpose, 'school_id' => $schoolId];

        return new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => $schoolId === null ? 'platform' : 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => $purpose,
        ]);
    };
});

afterEach(function (): void {
    $this->double->stop();
});

it('reads each listing flag from case status with a platform listing subject', function (): void {
    $status = new HttpListingReportStatus($this->client, $this->context);
    $id = '01920000-0000-7000-8000-0000000000a1';
    foreach ([true, false] as $open) {
        $this->double->plan([HttpListingReportStatus::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'active' => null, 'has_open_report' => $open, 'has_confirmed_violation' => ! $open, 'open_report_count' => null,
        ]]]]);
        expect($status->hasOpenReport($id))->toBe($open)
            ->and($status->hasConfirmedViolation($id))->toBe(! $open);
    }
    expect($this->exchanges)->toHaveCount(4);
    foreach ($this->exchanges as $exchange) {
        $request = json_decode((string) $exchange['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($exchange['request']->getUri()->getPath())->toBe('/internal/v1/case-status/read')
            ->and($request['payload'])->toBe(['subject_type' => 'listing', 'subject_id' => $id])
            ->and($request['scope'])->toBe(['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => 'case_status.read']);
    }
});

it('checks teaching sanctions for the canonical actor in platform scope', function (): void {
    $lookup = new HttpTeachingSanctionLookup($this->client, $this->context);
    $id = '01920000-0000-7000-8000-0000000000a1';
    foreach ([true, false] as $blocked) {
        $this->double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'blocked' => $blocked, 'sanction_ids' => $blocked ? [$id] : [],
        ]]]]);
        expect($lookup->hasBlockingSanction($id))->toBe($blocked);
    }
    expect($this->exchanges)->toHaveCount(2);
    foreach ($this->exchanges as $exchange) {
        $request = json_decode((string) $exchange['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
        expect($exchange['request']->getUri()->getPath())->toBe('/internal/v1/sanctions/check')
            ->and($request['payload'])->toBe(['actor_id' => $id, 'capability' => 'teaching'])
            ->and($request['scope'])->toBe(['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => 'sanctions.check']);
    }
});

it('fails closed on moderation read failures without retrying', function (string $scenario): void {
    $this->double->plan([
        HttpListingReportStatus::OPERATION => ['scenario' => $scenario, 'delay_ms' => 400],
        HttpTeachingSanctionLookup::OPERATION => ['scenario' => $scenario, 'delay_ms' => 400],
    ]);
    $status = new HttpListingReportStatus($this->client, $this->context);
    $lookup = new HttpTeachingSanctionLookup($this->client, $this->context);
    $id = '01920000-0000-7000-8000-0000000000a1';
    expect(fn () => $status->hasOpenReport($id))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $status->hasConfirmedViolation($id))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $lookup->hasBlockingSanction($id))->toThrow(CapabilityUnavailable::class)
        ->and($this->exchanges)->toHaveCount(3);
})->with(['reject', 'unavailable', 'stale', 'not_found', 'timeout']);

it('refuses null listing flags and malformed sanction results', function (): void {
    $this->double->plan([
        HttpListingReportStatus::OPERATION => ['scenario' => 'success', 'data' => ['result' => [
            'active' => true, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null,
        ]]],
        HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => false]],
    ]);
    $status = new HttpListingReportStatus($this->client, $this->context);
    $lookup = new HttpTeachingSanctionLookup($this->client, $this->context);
    $id = '01920000-0000-7000-8000-0000000000a1';
    expect(fn () => $status->hasOpenReport($id))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $status->hasConfirmedViolation($id))->toThrow(CapabilityUnavailable::class)
        ->and(fn () => $lookup->hasBlockingSanction($id))->toThrow(CapabilityUnavailable::class);
});

function marketplacePrescreenVerification(): array
{
    return ['id' => '01920000-0000-7000-8000-0000000000a1', 'listing_id' => '01920000-0000-7000-8000-0000000000a2', 'subject_type' => 'mkt_submissions'];
}

function marketplacePrescreenVerdict(string $verdict = 'allowed'): array
{
    return [
        'prescreen_id' => '01920000-0000-7000-8000-0000000000b1', 'verdict' => $verdict,
        'status' => 'active', 'complete' => $verdict !== 'held', 'current' => true,
        'object_revision' => 0, 'policy_version' => 1, 'revision' => 1,
        'held_id' => $verdict === 'held' ? '01920000-0000-7000-8000-0000000000b2' : null,
        'reasons' => ['review_reason'], 'content_out' => 'screened metadata',
    ];
}

it('requests prescreen directly from moderation and maps the verdict', function (string $remote, string $local): void {
    $port = new HttpPrescreenPort($this->client, $this->context);
    $verdict = marketplacePrescreenVerdict($remote);
    $this->double->plan([HttpPrescreenPort::OPERATION => ['scenario' => 'success', 'data' => ['result' => $verdict]]]);
    $out = ['verdict' => $local, 'request_id' => $verdict['prescreen_id'], 'reasons' => $verdict['reasons']];
    if ($remote === 'held') {
        $out['case_id'] = $verdict['held_id'];
    }
    $out['content_out'] = $verdict['content_out'];
    expect($port->start(marketplacePrescreenVerification()))->toBe($out)
        ->and($this->exchanges)->toHaveCount(1);
    $request = json_decode((string) $this->exchanges[0]['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    $body = json_encode(marketplacePrescreenVerification(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    expect($this->exchanges[0]['request']->getUri()->getPath())->toBe('/internal/v1/prescreen/request')
        ->and($request['operation_id'])->toBe(marketplacePrescreenVerification()['id'])
        ->and($request['scope'])->toBe(['type' => 'platform', 'owner' => 'moderation', 'id' => null, 'purpose' => 'prescreen.request'])
        ->and($request['payload'])->toBe([
            'owner' => 'commerce', 'object_type' => 'mkt_submissions', 'object_id' => marketplacePrescreenVerification()['id'],
            'object_revision' => 0, 'content_hash' => hash('sha256', $body), 'snapshot' => ['body' => $body],
            'age_band' => 'unknown', 'surface' => 'unknown', 'minor_surface' => true, 'school_id' => null,
        ]);
})->with([['allowed', 'allow'], ['held', 'hold'], ['rejected', 'reject']]);

it('reuses the persisted submission intent when a prescreen request is resumed', function (): void {
    $port = new HttpPrescreenPort($this->client, $this->context);
    $this->double->plan([HttpPrescreenPort::OPERATION => ['scenario' => 'success', 'data' => ['result' => marketplacePrescreenVerdict()]]]);
    $first = $port->start(marketplacePrescreenVerification());
    expect($port->start(marketplacePrescreenVerification()))->toBe($first)
        ->and($this->exchanges)->toHaveCount(2)
        ->and($this->exchanges[1]['response']->getHeaderLine('Edufy-Idempotent-Replay'))->toBe('true');
});

it('refuses an unusable prescreen verdict', function (array $change): void {
    $this->double->plan([HttpPrescreenPort::OPERATION => ['scenario' => 'success', 'data' => [
        'result' => array_replace(marketplacePrescreenVerdict(), $change),
    ]]]);
    $port = new HttpPrescreenPort($this->client, $this->context);
    expect(fn () => $port->start(marketplacePrescreenVerification()))->toThrow(CapabilityUnavailable::class);
})->with([
    'stale' => [['current' => false]],
    'revoked' => [['status' => 'revoked']],
    'incomplete' => [['complete' => false]],
    'different revision' => [['object_revision' => 1]],
    'hold without case' => [['verdict' => 'held', 'held_id' => null, 'complete' => false]],
    'malformed' => [['prescreen_id' => 'bad-id']],
]);

it('fails closed on prescreen failure without retrying', function (string $scenario): void {
    $this->double->plan([HttpPrescreenPort::OPERATION => ['scenario' => $scenario, 'delay_ms' => 400]]);
    $port = new HttpPrescreenPort($this->client, $this->context);
    expect(fn () => $port->start(marketplacePrescreenVerification()))->toThrow(CapabilityUnavailable::class)
        ->and($this->exchanges)->toHaveCount(1);
})->with(['reject', 'unavailable', 'stale', 'timeout']);

it('refuses missing prescreen subject metadata before IO', function (): void {
    $port = new HttpPrescreenPort($this->client, $this->context);
    expect(fn () => $port->start([]))->toThrow(CapabilityUnavailable::class)
        ->and($this->exchanges)->toBe([]);
});

it('binds the marketplace prescreen port to the direct moderation adapter', function (): void {
    $app = new Application(dirname(marketplaceModerationContracts()).'/apps/commerce');
    $app->instance('env', 'testing');
    (new MarketplaceServiceProvider($app))->register();
    expect($app->make(PrescreenPort::class))->toBeInstanceOf(HttpPrescreenPort::class);
});
