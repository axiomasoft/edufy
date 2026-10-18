<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Government\Infrastructure\Clients\School\HttpSchoolAttestationCounts;

/** School attestation consumer adapter against the school contract double. */
const GOV_ATT_SCHOOL = '01920000-0000-7000-8000-0000000006a1';

beforeEach(function (): void {
    $dir = __DIR__;
    while (! is_dir($dir.'/contracts/_shared')) {
        $dir = dirname($dir);
    }
    $run = getenv('TEST_RUN_ID') ?: 'local';
    $autoload = dirname((string) (new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $catalog = new ContractCatalog($dir.'/contracts');
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'government',
        sys_get_temp_dir().'/edufy-wire-'.$run.'/government-attestation-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->reader = new HttpSchoolAttestationCounts(new WireClient($catalog, $this->double->endpoint(), ['default' => 0.3]),
        fn (string $school, string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => 'school', 'owner' => 'school', 'id' => $school, 'purpose' => $purpose]));
});

afterEach(function (): void {
    $this->double->stop();
});

it('returns the school counts', function (): void {
    $this->double->plan(['school.school_attestation_counts_reader.counts' => ['scenario' => 'success', 'data' => ['result' => ['gia_participants_count' => 3, 'gia_passed_count' => 2]]]]);

    expect($this->reader->counts(GOV_ATT_SCHOOL, '01920000-0000-7000-8000-0000000006b1', '2025-09-01', '2026-06-30'))
        ->toBe(['gia_participants_count' => 3, 'gia_passed_count' => 2]);
});

it('fails closed when the school does not answer', function (): void {
    $this->double->plan(['school.school_attestation_counts_reader.counts' => ['scenario' => 'unavailable']]);

    expect(fn () => $this->reader->counts(GOV_ATT_SCHOOL, '01920000-0000-7000-8000-0000000006b1', '2025-09-01', '2026-06-30'))->toThrow(CapabilityUnavailable::class);
});
