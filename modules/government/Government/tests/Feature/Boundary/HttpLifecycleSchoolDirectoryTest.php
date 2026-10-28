<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Infrastructure\Clients\Platform\HttpAcknowledgedLifecycleSchoolDirectory;

beforeEach(function (): void {
    $root = dirname(__DIR__, 6);
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->directoryDouble = (new DoubleServer($root.'/contracts', 'platform', 'government',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/government-directory-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->directoryScopes = [];
    $this->directoryPort = new HttpAcknowledgedLifecycleSchoolDirectory(new WireClient(new ContractCatalog($root.'/contracts'), $this->directoryDouble->endpoint(), ['default' => 0.3]),
        function (string $purpose): CallContext {
            $scope = ['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => $purpose];
            $this->directoryScopes[] = $scope;

            return new CallContext(CallContext::uuid(), CallContext::uuid(), $scope);
        });
});

afterEach(function (): void {
    $this->directoryDouble->stop();
});

it('reads the current acknowledged school ids through the existing platform operation', function (): void {
    $ids = ['01920000-0000-7000-8000-000000000002', '01920000-0000-7000-8000-000000000001'];
    $this->directoryDouble->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'success', 'data' => ['result' => ['acknowledgement_id' => '01920000-0000-7000-8000-000000000099', 'version' => 1, 'total' => count($ids), 'school_ids' => $ids, 'next_offset' => null]]]]);
    expect($this->directoryPort->schoolIds())->toBe($ids)
        ->and($this->directoryScopes)->toBe([['type' => 'platform', 'owner' => 'platform', 'id' => null, 'purpose' => 'lifecycle_school_directory.read']]);
});

it('refuses empty or malformed directory replies rather than completing an empty generation', function (array $ids): void {
    $this->directoryDouble->plan(['platform.lifecycle_school_directory.read' => ['scenario' => 'success', 'data' => ['result' => ['acknowledgement_id' => '01920000-0000-7000-8000-000000000099', 'version' => 1, 'total' => count($ids), 'school_ids' => $ids, 'next_offset' => null]]]]);
    expect(fn () => $this->directoryPort->schoolIds())->toThrow(CapabilityUnavailable::class);
})->with(['empty' => [[]], 'empty id' => [['']], 'non-string' => [[1]], 'object' => [['school' => 'a']]]);

it('fails closed on a directory outage or rejected credential', function (string $scenario): void {
    $this->directoryDouble->plan(['platform.lifecycle_school_directory.read' => ['scenario' => $scenario, 'delay_ms' => 900]]);
    expect(fn () => $this->directoryPort->schoolIds())->toThrow(CapabilityUnavailable::class);
})->with(['unavailable', 'reject', 'timeout']);
