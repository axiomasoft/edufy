<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\AgeBand;
use AiCore\Application\Ports\Identity\StudentAgeReader;
use AiCore\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use AiCore\Infrastructure\Unavailable\IdentityStudentAgeReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

uses(ServiceTestCase::class);

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-age-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->ages = new HttpStudentAgeReader(new WireClient($catalog, $this->double->endpoint()), static fn (string $purpose): CallContext => new CallContext(
        CallContext::uuid(), CallContext::uuid(), ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose],
    ));
    $this->student = '01920000-0000-7000-8000-000000000001';
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('reads only owner age facts and maps their declared types', function (): void {
    $this->double->plan([
        'identity.student_age_reader.is_minor' => ['scenario' => 'success', 'data' => ['result' => true]],
        'identity.student_age_reader.age_band' => ['scenario' => 'success', 'data' => ['result' => 'teen']],
        'identity.student_age_reader.age_years' => ['scenario' => 'success', 'data' => ['result' => 16]],
    ]);
    expect($this->ages->isMinor($this->student))->toBeTrue()
        ->and($this->ages->ageBand($this->student))->toBe(AgeBand::Teen)
        ->and($this->ages->ageYears($this->student))->toBe(16);
});

it('keeps missing birth-date facts unknown rather than adult', function (): void {
    $this->double->plan([
        'identity.student_age_reader.is_minor' => ['scenario' => 'success', 'data' => ['result' => null]],
        'identity.student_age_reader.age_band' => ['scenario' => 'success', 'data' => ['result' => 'unknown']],
        'identity.student_age_reader.age_years' => ['scenario' => 'success', 'data' => ['result' => null]],
    ]);
    expect($this->ages->isMinor($this->student))->toBeNull()
        ->and($this->ages->ageBand($this->student))->toBe(AgeBand::Unknown)
        ->and($this->ages->ageYears($this->student))->toBeNull();
});

it('fails closed on owner refusal and unavailability', function (string $scenario): void {
    $this->double->plan(['identity.student_age_reader.age_years' => ['scenario' => $scenario]]);
    expect(fn () => $this->ages->ageYears($this->student))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('refuses an invalid owner age classification', function (): void {
    $this->double->plan(['identity.student_age_reader.age_band' => ['scenario' => 'success', 'data' => ['result' => 'unrecognized']]]);
    expect(fn () => $this->ages->ageBand($this->student))->toThrow(CapabilityUnavailable::class);
});

it('binds the configured client and refuses by name without configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(StudentAgeReader::class))->toBeInstanceOf(HttpStudentAgeReader::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(StudentAgeReader::class))->toBeInstanceOf(IdentityStudentAgeReader::class);
});
