<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\CrisisStakeholderReader;
use AiCore\Infrastructure\Clients\Identity\HttpCrisisStakeholderReader;
use AiCore\Infrastructure\Unavailable\IdentityCrisisStakeholderReader;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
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
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-crisis-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->tenant = app(TenantContext::class);
    $this->reader = new HttpCrisisStakeholderReader(new WireClient($catalog, $this->double->endpoint()), $this->tenant);
    $this->school = '01920000-0000-7000-8000-000000000001';
    $this->student = '01920000-0000-7000-8000-000000000002';
    $this->parent = '01920000-0000-7000-8000-000000000003';
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('reads typed current recipient facts through Identity in its school context', function (): void {
    $this->double->plan(['identity.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->parent]]]]);
    expect($this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->recipientUserIds($this->student, ['legal_representative'])))
        ->toBe([$this->parent]);
});

it('keeps an answered empty list and rechecks it after an earlier recipient answer', function (): void {
    $read = fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->recipientUserIds($this->student, ['legal_representative']));
    $this->double->plan(['identity.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => [$this->parent]]]]);
    expect($read())->toBe([$this->parent]);
    $this->double->plan(['identity.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => []]]]);
    expect($read())->toBe([]);
});

it('does not turn owner failures into an answered empty recipient list', function (string $scenario): void {
    $this->double->plan(['identity.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => $scenario]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->recipientUserIds($this->student, ['director'])))
        ->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('rejects malformed owner recipient references', function (): void {
    $this->double->plan(['identity.crisis_stakeholder_reader.recipient_user_ids' => ['scenario' => 'success', 'data' => ['result' => ['invalid']]]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->recipientUserIds($this->student, ['director'])))
        ->toThrow(CapabilityUnavailable::class);
});

it('requires an explicit school contour before reading recipients', function (): void {
    foreach ([TenantKey::platform(), new TenantKey('club', $this->school)] as $scope) {
        expect(fn () => $this->tenant->runFor($scope, fn () => $this->reader->recipientUserIds($this->student, ['director'])))
            ->toThrow(CapabilityUnavailable::class);
    }
});

it('rejects malformed subject and role references before granting any recipient facts', function (): void {
    foreach ([['invalid', ['director']], [$this->student, [123]]] as [$student, $roles]) {
        expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->reader->recipientUserIds($student, $roles)))
            ->toThrow(CapabilityUnavailable::class);
    }
});

it('selects the configured provider and names absent configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(HttpCrisisStakeholderReader::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(CrisisStakeholderReader::class))->toBeInstanceOf(IdentityCrisisStakeholderReader::class)
        ->and(fn () => app(CrisisStakeholderReader::class)->recipientUserIds($this->student, ['director']))->toThrow(CapabilityUnavailable::class);
});
