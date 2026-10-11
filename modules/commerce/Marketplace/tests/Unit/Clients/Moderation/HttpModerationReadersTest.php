<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Marketplace\Infrastructure\Clients\Moderation\HttpListingReportStatus;
use Marketplace\Infrastructure\Clients\Moderation\HttpTeachingSanctionLookup;

/** C5.1 consumer adapters against the moderation contract double (component result, not integration). */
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

it('asks listing report status in the platform scope and never treats an outage as no report', function (): void {
    $status = new HttpListingReportStatus($this->client, $this->context);
    $this->double->plan([
        'moderation.listing_report_status.has_open_report' => ['scenario' => 'success', 'data' => ['result' => true]],
        'moderation.listing_report_status.has_confirmed_violation' => ['scenario' => 'success', 'data' => ['result' => false]],
    ]);
    expect($status->hasOpenReport('01920000-0000-7000-8000-0000000000a1'))->toBeTrue()
        ->and($status->hasConfirmedViolation('01920000-0000-7000-8000-0000000000a1'))->toBeFalse()
        ->and($this->scopes)->toBe([null, null]);

    foreach (['reject', 'unavailable', 'stale'] as $scenario) {
        $this->double->plan(['moderation.listing_report_status.has_open_report' => ['scenario' => $scenario]]);
        expect(fn () => $status->hasOpenReport('01920000-0000-7000-8000-0000000000a1'))->toThrow(CapabilityUnavailable::class);
    }
});

it('looks up blocking teaching sanctions and fails closed on timeout', function (): void {
    $lookup = new HttpTeachingSanctionLookup($this->client, $this->context);
    $this->double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'success', 'data' => ['result' => true]]]);
    expect($lookup->hasBlockingSanction('01920000-0000-7000-8000-0000000000a1'))->toBeTrue();

    $this->double->plan([HttpTeachingSanctionLookup::OPERATION => ['scenario' => 'timeout']]);
    expect(fn () => $lookup->hasBlockingSanction('01920000-0000-7000-8000-0000000000a1'))->toThrow(CapabilityUnavailable::class);
});
