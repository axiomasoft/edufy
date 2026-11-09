<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\StudentAgeReader;
use AiCore\Infrastructure\Clients\Identity\HttpStudentAgeReader;
use AiCore\Infrastructure\Unavailable\IdentityStudentAgeReader;
use Composer\Autoload\ClassLoader;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;

uses(ServiceTestCase::class);

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'identity', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-age-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->ages = new HttpStudentAgeReader(new WireClient($catalog, $this->double->endpoint()));
    $this->student = '01920000-0000-7000-8000-000000000001';
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

function aiPrincipal(string $id, ?int $years, ?string $band, ?bool $minor): array
{
    return ['account_id' => $id, 'exists' => true, 'canonical_id' => $id, 'history_ids' => [$id], 'status' => 'active', 'writable' => true,
        'platform_administrator' => false, 'notifiable' => true, 'age' => ['years' => $years, 'band' => $band, 'minor' => $minor]];
}

it('reads the owner age in whole years from principal.resolve', function (): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [aiPrincipal($this->student, 16, 'teen', true)]]]]]);
    expect($this->ages->ageYears($this->student))->toBe(16);
});

it('keeps missing birth-date facts unknown rather than adult', function (): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [aiPrincipal($this->student, null, null, null)]]]]]);
    expect($this->ages->ageYears($this->student))->toBeNull();
});

it('fails closed on owner refusal and unavailability', function (string $scenario): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => $scenario]]);
    expect(fn () => $this->ages->ageYears($this->student))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('refuses an answer about another account', function (): void {
    $this->double->plan(['identity.principal.resolve' => ['scenario' => 'success', 'data' => ['result' => ['accounts' => [aiPrincipal('01920000-0000-7000-8000-000000000009', 16, 'teen', true)]]]]]);
    expect(fn () => $this->ages->ageYears($this->student))->toThrow(CapabilityUnavailable::class);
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
