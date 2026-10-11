<?php

declare(strict_types=1);

use Analytics\Infrastructure\Clients\Moderation\HttpSchoolModerationAnalyticsReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

/** C5.1 consumer adapter against the moderation contract double (component result, not integration). */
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

it('reads the open report count in the school scope and fails closed on reject, outage and timeout', function (): void {
    $op = HttpSchoolModerationAnalyticsReader::OPERATION;
    $reader = new HttpSchoolModerationAnalyticsReader($this->client, $this->context);
    $this->double->plan([$op => ['scenario' => 'success', 'data' => ['result' => 3]]]);
    expect($reader->openReportCount('01920000-0000-7000-8000-0000000000a1'))->toBe(3)
        ->and($this->scopes)->toBe(['01920000-0000-7000-8000-0000000000a1']);

    foreach (['reject', 'unavailable', 'timeout'] as $scenario) {
        $this->double->plan([$op => ['scenario' => $scenario]]);
        expect(fn () => $reader->openReportCount('01920000-0000-7000-8000-0000000000a1'))->toThrow(CapabilityUnavailable::class);
    }
});
