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
    config()->set('identity.wire.credentials', [['caller' => 'school', 'sha256' => hash('sha256', PRIVACY_REVIEW_BEARER), 'testing' => true,
        'operations' => ['identity.privacy_review_authority.authorize']]]);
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

function privacyReviewFacts(?string $role): array
{
    return ['actor_id' => test()->actor, 'memberships' => [],
        'roles' => [['permission' => 'app.contingent.vetting.review', 'role' => $role]], 'decision_version' => 'v1:current'];
}

it('uses School actor context in the existing native privacy authorizer', function (): void {
    $this->double->plan([
        'school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => privacyReviewFacts('director')]],
    ]);
    expect(app(SchoolPermissionReader::class))->toBeInstanceOf(HttpSchoolPermissionReader::class);
    $native = app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor));
    expect($native)->toBe('director');
    $response = privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school);
    expect($response->status())->toBe(200, (string) $response->getContent())->and($response->json('data.result'))->toBe('director')
        ->and(privacyReviewWire('school-permission-reader/role-for', ['actor_id' => $this->actor, 'permission' => 'app.contingent.vetting.review'], $this->school)->status())->toBe(404)
        ->and(privacyReviewWire('school-permission-reader/actor-ids-for', ['permission' => 'app.contingent.vetting.review'], $this->school)->status())->toBe(404);
});

it('rechecks current role facts after withdrawal instead of caching a prior grant', function (): void {
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => privacyReviewFacts('director')]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(200);
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => privacyReviewFacts(null)]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(403);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor)))
        ->toThrow(AuthorizationException::class);
});

it('preserves an answered null role without granting a privacy review', function (): void {
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => privacyReviewFacts(null)]]]);
    expect(app(TenantContext::class)->runFor(new TenantKey('school', $this->school),
        fn () => app(SchoolPermissionReader::class)->roleFor($this->actor, 'app.contingent.vetting.review')))->toBeNull()
        ->and(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(403);
});

it('keeps unanswered School permission facts unavailable', function (string $scenario): void {
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => $scenario]]);
    expect(fn () => app(TenantContext::class)->runFor(new TenantKey('school', $this->school), fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
})->with(['reject', 'unavailable']);

it('rejects malformed owner permission facts', function (): void {
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => 123]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
});

it('refuses a platform-only grant in a school and rejects incompatible scopes and actor references', function (): void {
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor, 'platform_only' => true], $this->school)->status())->toBe(403)
        ->and(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school, 'school')->status())->toBe(403)
        ->and(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => 'invalid'], $this->school)->status())->toBe(422)
        ->and(privacyReviewWire('school-permission-reader/actor-ids-for', ['permission' => 'app.contingent.vetting.review'], null)->status())->toBe(404);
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
    config()->set('identity.wire.credentials.0.operations', []);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(403);
});

it('refuses actor context for another actor school or permission', function (string $invalid): void {
    $facts = privacyReviewFacts('director');
    if ($invalid === 'actor') {
        $facts['actor_id'] = (string) Str::uuid7();
    } elseif ($invalid === 'permission') {
        $facts['roles'][0]['permission'] = 'other.permission';
    } else {
        $facts['memberships'] = [['school_id' => (string) Str::uuid7(), 'student' => false, 'parent' => false,
            'staff' => true, 'staff_verified' => true, 'positions' => ['director'], 'homeroom_class_ids' => [], 'teaching_class_ids' => []]];
    }
    $this->double->plan(['school.actor_context.resolve' => ['scenario' => 'success', 'data' => ['result' => $facts]]]);
    expect(privacyReviewWire('privacy-review-authority/authorize', ['actor_id' => $this->actor], $this->school)->status())->toBe(503);
})->with(['actor', 'school', 'permission']);
