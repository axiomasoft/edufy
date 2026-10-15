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
use Identity\Contracts\PrivacyReviewAuthority;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Infrastructure\Clients\School\HttpSchoolPermissionReader;
use Identity\Infrastructure\Composition\UnavailableSchoolPermissionReader;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(ServiceTestCase::class);

const PRIVACY_REVIEW_BEARER = 'identity-privacy-review-test-secret-01';

beforeEach(function (): void {
    $catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($catalog->contractsDir, 'school', 'identity',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/identity-privacy-'.bin2hex(random_bytes(4)), $autoload))->start();
    $endpoint = $this->double->endpoint();
    putenv('IDENTITY_SCHOOL_URL='.$endpoint->baseUrl);
    putenv('IDENTITY_SCHOOL_CREDENTIAL='.substr($endpoint->authorization(), 7));
    app()->forgetInstance(SchoolPermissionReader::class);
    config()->set('identity.wire.credentials', [['caller' => 'academy', 'sha256' => hash('sha256', PRIVACY_REVIEW_BEARER), 'testing' => true,
        'operations' => ['identity.privacy_review_authority.authorize', 'identity.school_permission_reader.role_for', 'identity.school_permission_reader.actor_ids_for']]]);
    app()->forgetInstance(WireKernel::class);
    $this->school = (string) Str::uuid7();
    $this->actor = (string) Str::uuid7();
});

afterEach(function (): void {
    $this->double->stop();
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
});

function privacyReviewWire(string $path, array $payload, ?string $school, string $owner = 'identity'): TestResponse
{
    return test()->withToken(PRIVACY_REVIEW_BEARER)->postJson('/internal/v1/'.$path, [
        'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
        'scope' => ['type' => $school === null ? 'platform' : 'school', 'owner' => $owner, 'id' => $school, 'purpose' => 'privacy_review.read'],
        'reason' => null, 'payload' => $payload,
    ]);
}

it('uses the configured School adapter in the existing native privacy authorizer and facade', function (): void {
    $this->double->plan([
        'school.school_permission_reader.role_for' => ['scenario' => 'success', 'data' => ['result' => 'director']],
        'school.school_permission_reader.actor_ids_for' => ['scenario' => 'success', 'data' => ['result' => [$this->actor]]],
    ]);
    expect(app(SchoolPermissionReader::class))->toBeInstanceOf(HttpSchoolPermissionReader::class);
    $native = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor));
    expect($native)->toBe('director');
    $response = privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school);
    expect($response->status())->toBe(200, (string) $response->getContent())->and($response->json('data.result'))->toBe('director')
        ->and(privacyReviewWire('school-permission-reader/role-for', ['actor_id' => $this->actor, 'permission' => 'app.contingent.vetting.review'], $this->school)->json('data.result'))->toBe('director')
        ->and(privacyReviewWire('school-permission-reader/actor-ids-for', ['permission' => 'app.contingent.vetting.review'], $this->school)->json('data.result'))->toBe([$this->actor]);
});

it('rechecks current role facts after withdrawal instead of caching a prior grant', function (): void {
    $this->double->plan(['school.school_permission_reader.role_for' => ['scenario' => 'success', 'data' => ['result' => 'director']]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(200);
    $this->double->plan(['school.school_permission_reader.role_for' => ['scenario' => 'success', 'data' => ['result' => null]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(403);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor)))
        ->toThrow(AuthorizationException::class);
});

it('preserves answered null role and empty actor facts', function (): void {
    $this->double->plan([
        'school.school_permission_reader.role_for' => ['scenario' => 'success', 'data' => ['result' => null]],
        'school.school_permission_reader.actor_ids_for' => ['scenario' => 'success', 'data' => ['result' => []]],
    ]);
    $response = privacyReviewWire('school-permission-reader/role-for', ['actor_id' => $this->actor, 'permission' => 'app.contingent.vetting.review'], $this->school);
    expect($response->status())->toBe(200)->and($response->json('data.result'))->toBeNull()
        ->and(privacyReviewWire('school-permission-reader/actor-ids-for', ['permission' => 'app.contingent.vetting.review'], $this->school)->json('data.result'))->toBe([]);
});

it('keeps unanswered School permission facts unavailable', function (string $scenario): void {
    $this->double->plan(['school.school_permission_reader.role_for' => ['scenario' => $scenario]]);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
})->with(['reject', 'unavailable']);

it('rejects malformed owner permission facts', function (): void {
    $this->double->plan(['school.school_permission_reader.role_for' => ['scenario' => 'success', 'data' => ['result' => 123]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
});

it('refuses a platform-only grant in a school and rejects incompatible scopes and actor references', function (): void {
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor, 'platform_only' => true], $this->school)->status())->toBe(403)
        ->and(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school, 'school')->status())->toBe(403)
        ->and(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => 'invalid'], $this->school)->status())->toBe(422)
        ->and(privacyReviewWire('school-permission-reader/actor-ids-for', ['permission' => 'app.contingent.vetting.review'], null)->status())->toBe(403);
});

it('names the absent platform moderation provider without fabricating platform authority', function (): void {
    expect(fn () => app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class, 'identity.platform_moderation');
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], null)->status())->toBe(503);
});

it('binds explicit unavailability when School is not configured', function (): void {
    putenv('IDENTITY_SCHOOL_URL');
    putenv('IDENTITY_SCHOOL_CREDENTIAL');
    app()->forgetInstance(SchoolPermissionReader::class);
    expect(app(SchoolPermissionReader::class))->toBeInstanceOf(UnavailableSchoolPermissionReader::class);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
});

it('enforces the caller allowlist before resolving authority', function (): void {
    config()->set('identity.wire.credentials.0.operations', ['identity.school_permission_reader.role_for']);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(403);
});
