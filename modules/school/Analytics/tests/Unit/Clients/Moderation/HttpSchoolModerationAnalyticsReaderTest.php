<?php

declare(strict_types=1);

use Analytics\Infrastructure\Clients\Moderation\HttpSchoolModerationAnalyticsReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;

/** Consumer adapter against the moderation contract double (component result, not integration). */
function analyticsModerationContracts(): string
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
    $this->catalog = new ContractCatalog(analyticsModerationContracts());
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'moderation', 'school',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/analytics-mod-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->exchanges = [];
    $stack = HandlerStack::create();
    $stack->push(Middleware::history($this->exchanges));
    $this->client = new WireClient($this->catalog, $this->double->endpoint(), budgets: ['default' => 0.2], http: new Client(['handler' => $stack]));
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

it('reads the open report count from the school case status in the matching school scope', function (string $schoolId, int $count): void {
    $reader = new HttpSchoolModerationAnalyticsReader($this->client, $this->context);
    $this->double->plan(['moderation.case_status.read' => ['scenario' => 'success', 'data' => ['result' => [
        'active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => $count,
    ]]]]);
    expect($reader->openReportCount($schoolId))->toBe($count)
        ->and($this->scopes)->toBe([$schoolId])
        ->and($this->exchanges)->toHaveCount(1);

    $exchange = $this->exchanges[0];
    $request = json_decode((string) $exchange['request']->getBody(), true, flags: JSON_THROW_ON_ERROR);
    expect($exchange['request']->getUri()->getPath())->toBe('/internal/v1/case-status/read')
        ->and($request['payload'])->toBe(['subject_type' => 'school', 'subject_id' => $schoolId])
        ->and($request['scope'])->toBe(['type' => 'school', 'owner' => 'moderation', 'id' => $schoolId, 'purpose' => 'case_status.read']);
})->with([
    'open reports' => ['01920000-0000-7000-8000-0000000000a1', 3],
    'no open reports in another school' => ['01920000-0000-7000-8000-0000000000a2', 0],
]);

it('fails closed on case status failures without retrying', function (string $scenario): void {
    $this->double->plan(['moderation.case_status.read' => ['scenario' => $scenario, 'delay_ms' => 400]]);
    $reader = new HttpSchoolModerationAnalyticsReader($this->client, $this->context);
    expect(fn () => $reader->openReportCount('01920000-0000-7000-8000-0000000000a1'))->toThrow(CapabilityUnavailable::class)
        ->and($this->exchanges)->toHaveCount(1);
})->with(['reject', 'unavailable', 'stale', 'not_found', 'timeout']);

it('refuses an unanswered or malformed school report count without defaulting to zero', function (mixed $result): void {
    $this->double->plan(['moderation.case_status.read' => ['scenario' => 'success', 'data' => ['result' => $result]]]);
    $reader = new HttpSchoolModerationAnalyticsReader($this->client, $this->context);
    expect(fn () => $reader->openReportCount('01920000-0000-7000-8000-0000000000a1'))->toThrow(CapabilityUnavailable::class)
        ->and($this->exchanges)->toHaveCount(1);
})->with([
    'unanswered school count' => [['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => null]],
    'negative count' => [['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => -1]],
    'string count' => [['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null, 'open_report_count' => '3']],
    'missing count' => [['active' => null, 'has_open_report' => null, 'has_confirmed_violation' => null]],
    'legacy scalar' => [3],
]);
