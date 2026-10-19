<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentScope;
use AiCore\Application\Ports\Identity\ConsentService;
use AiCore\Infrastructure\Clients\Identity\HttpConsentService;
use AiCore\Infrastructure\Unavailable\IdentityConsentService;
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
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-consent-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->consents = new HttpConsentService(new WireClient($catalog, $this->double->endpoint()), app(TenantContext::class));
    $this->student = '01920000-0000-7000-8000-000000000001';
    $this->school = '01920000-0000-7000-8000-000000000002';
    $this->record = ['id' => '01920000-0000-7000-8000-000000000003', 'actor_id' => '01920000-0000-7000-8000-000000000004',
        'student_id' => $this->student, 'type' => 'personal_data', 'school_id' => $this->school,
        'policy_version' => 'v1', 'granted' => false, 'granted_at' => '2026-10-16T00:00:00Z'];
});

afterEach(function (): void {
    $this->double->stop();
    app(TenantContext::class)->clear();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('reads actual grant revocation and absence without caching an earlier grant', function (): void {
    foreach ([true, false] as $granted) {
        $this->double->plan(['identity.consent_service.current' => ['scenario' => 'success', 'data' => ['result' => array_replace($this->record, ['granted' => $granted])]]]);
        $answer = $this->consents->current($this->student, 'personal_data', ConsentScope::School, $this->school);
        expect($answer->granted)->toBe($granted)->and($answer->studentId)->toBe($this->student)->and($answer->schoolId)->toBe($this->school);
    }
    $this->double->plan(['identity.consent_service.current' => ['scenario' => 'success', 'data' => ['result' => null]]]);
    expect($this->consents->current($this->student, 'personal_data', ConsentScope::School, $this->school))->toBeNull();
});

it('uses the current explicit tenant for scoped consent and handles false is-granted', function (): void {
    $this->double->plan([
        'identity.consent_service.current_scoped' => ['scenario' => 'success', 'data' => ['result' => $this->record]],
        'identity.consent_service.is_granted' => ['scenario' => 'success', 'data' => ['result' => false]],
    ]);
    app(TenantContext::class)->runFor(new TenantKey('school', $this->school), function (): void {
        expect($this->consents->currentScoped($this->student, 'personal_data', 'club', $this->school)->granted)->toBeFalse();
        expect($this->consents->isGranted($this->student, 'personal_data', $this->school))->toBeFalse();
    });
});

it('refuses schema-valid consent for a different subject type or school', function (string $field, mixed $value): void {
    $this->double->plan(['identity.consent_service.current' => ['scenario' => 'success', 'data' => ['result' => array_replace($this->record, [$field => $value])]]]);
    expect(fn () => $this->consents->current($this->student, 'personal_data', ConsentScope::School, $this->school))->toThrow(CapabilityUnavailable::class);
})->with([['student_id', '01920000-0000-7000-8000-000000000099'], ['type', 'another_purpose'], ['school_id', null]]);

it('fails closed on owner refusal and unavailability', function (string $scenario): void {
    $this->double->plan(['identity.consent_service.current' => ['scenario' => $scenario]]);
    expect(fn () => $this->consents->current($this->student, 'personal_data', ConsentScope::School, $this->school))->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('resolves the production read binding without the removed consent-ceiling decorator', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(ConsentService::class))->toBeInstanceOf(HttpConsentService::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(ConsentService::class))->toBeInstanceOf(IdentityConsentService::class);
});
