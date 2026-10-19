<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Testing\DoubleServer;
use Identity\Application\Ports\School\CrisisStakeholderReader;
use Identity\Infrastructure\Clients\School\HttpCrisisStakeholderReader;
use Identity\Infrastructure\Unavailable\SchoolCrisisStakeholderReader;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class);

const IDENTITY_CRISIS_BEARER = 'identity-crisis-stakeholder-test-secret-01';

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'identity',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/identity-crisis-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('IDENTITY_SCHOOL_URL='.$endpoint->baseUrl);
    putenv('IDENTITY_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), 7));
    config()->set('identity.wire.credentials', [['caller' => 'ai', 'sha256' => hash('sha256', IDENTITY_CRISIS_BEARER), 'testing' => true,
        'operations' => ['identity.crisis_stakeholder_reader.recipient_user_ids']]]);
    app()->forgetInstance(WireKernel::class);
    $this->school = (string) Str::uuid7();
    $this->student = (string) Str::uuid7();
    $this->parent = (string) Str::uuid7();
});

afterEach(function (): void {
    $this->double->stop();
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
});

function identityCrisisWire(string $student, array $roles, ?string $school, string $owner = 'identity'): TestResponse
{
    return test()->withToken(IDENTITY_CRISIS_BEARER)->postJson('/internal/v1/crisis-stakeholder-reader/recipient-user-ids', [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'crisis_stakeholders.read'],
        'reason' => null, 'payload' => ['student_id' => $student, 'roles' => $roles],
    ]);
}

it('delegates current recipient facts through the configured School adapter and Identity facade', function (): void {
    $this->double->plan(['school.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->parent]]]]);
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(HttpCrisisStakeholderReader::class);
    $direct = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisStakeholderReader::class)->recipientUserIds($this->student, ['legal_representative']));
    expect($direct)->toBe([$this->parent]);
    $response = identityCrisisWire($this->student, ['legal_representative'], $this->school);
    expect($response->status())->toBe(200, (string) $response->getContent())->and($response->json('data.result'))->toBe([$this->parent]);
});

it('preserves an answered empty list and rechecks it after a prior recipient answer', function (): void {
    $this->double->plan(['school.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->parent]]]]);
    expect(identityCrisisWire($this->student, ['legal_representative'], $this->school)->json('data.result'))->toBe([$this->parent]);
    $this->double->plan(['school.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => []]]]);
    $response = identityCrisisWire($this->student, ['legal_representative'], $this->school);
    expect($response->status())->toBe(200)->and($response->json('data.result'))->toBe([]);
});

it('keeps an unanswered School read unavailable', function (string $scenario): void {
    $this->double->plan(['school.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => $scenario]]);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(CrisisStakeholderReader::class)->recipientUserIds($this->student, ['director'])))
        ->toThrow(CapabilityUnavailable::class);
    expect(identityCrisisWire($this->student, ['director'], $this->school)->status())->toBe(503);
})->with(['reject', 'unavailable']);

it('rejects malformed owner references rather than forwarding them as recipients', function (): void {
    $this->double->plan(['school.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => ['not-a-uuid']]]]);
    expect(identityCrisisWire($this->student, ['director'], $this->school)->status())->toBe(503);
});

it('requires school scope and typed subject and role references', function (): void {
    expect(identityCrisisWire($this->student, ['director'], null)->status())->toBe(403)
        ->and(identityCrisisWire($this->student, ['director'], $this->school, 'school')->status())->toBe(403)
        ->and(identityCrisisWire('invalid', ['director'], $this->school)->status())->toBe(422)
        ->and(identityCrisisWire($this->student, [123], $this->school)->status())->toBe(422);
});

it('names missing School configuration and refuses a platform reader call', function (): void {
    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(CrisisStakeholderReader::class)->recipientUserIds($this->student, ['director'])))
        ->toThrow(CapabilityUnavailable::class);
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(SchoolCrisisStakeholderReader::class);
    expect(identityCrisisWire($this->student, ['director'], $this->school)->status())->toBe(503);
});

it('enforces the caller operation allowlist', function (): void {
    config()->set('identity.wire.credentials.0.operations', []);
    expect(identityCrisisWire($this->student, ['director'], $this->school)->status())->toBe(403);
});
