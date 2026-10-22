<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\PrivacyReviewAuthority;
use AiCore\Infrastructure\Clients\Identity\HttpPrivacyReviewAuthority;
use AiCore\Infrastructure\Unavailable\IdentityPrivacyReviewAuthority;
use Composer\Autoload\ClassLoader;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Testing\DoubleServer;
use Illuminate\Auth\Access\AuthorizationException;

uses(ServiceTestCase::class);

beforeEach(function (): void {
    $this->catalog = new ContractCatalog(dirname(base_path(), 2).'/contracts');
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2).'/autoload.php';
    $this->double = (new DoubleServer($this->catalog->contractsDir, 'identity', 'ai',
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-privacy-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->tenant = app(TenantContext::class);
    $this->authority = new HttpPrivacyReviewAuthority(new WireClient($this->catalog, $this->double->endpoint()), $this->tenant);
    $this->school = '01920000-0000-7000-8000-000000000001';
    $this->actor = '01920000-0000-7000-8000-000000000002';
});

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('reads the current owner granting role in the explicit school contour', function (): void {
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => 'success', 'data' => ['result' => ['allowed' => true, 'basis' => 'director', 'decision_version' => 'r1']]]]);
    expect($this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->authority->authorize($this->actor)))->toBe('director');
});

it('does not reuse a prior grant when the next owner read is unavailable', function (): void {
    $read = fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->authority->authorize($this->actor));
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => 'success', 'data' => ['result' => ['allowed' => true, 'basis' => 'director', 'decision_version' => 'r1']]]]);
    expect($read())->toBe('director');
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => 'unavailable']]);
    expect($read)->toThrow(CapabilityUnavailable::class);
});

it('keeps unanswered owner authority unavailable', function (string $scenario): void {
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => $scenario]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->authority->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class);
})->with(['reject', 'unavailable']);

it('rejects empty and malformed role answers', function (mixed $role): void {
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => 'success', 'data' => ['result' => ['allowed' => true, 'basis' => $role, 'decision_version' => 'r1']]]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->authority->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class);
})->with(['empty' => [''], 'missing' => [null]]);

it('treats an owner deny as an authorization refusal', function (): void {
    $this->double->plan(['identity.global_grants.evaluate' => ['scenario' => 'success', 'data' => ['result' => ['allowed' => false, 'basis' => null, 'decision_version' => 'r1']]]]);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $this->authority->authorize($this->actor)))
        ->toThrow(AuthorizationException::class);
});

it('rejects an invalid opaque actor before requesting authority', function (): void {
    expect(fn () => $this->authority->authorize('invalid'))->toThrow(AuthorizationException::class);
});

it('rejects unsupported tenant contours before requesting authority', function (): void {
    expect(fn () => $this->tenant->runFor(new TenantKey('club', $this->school), fn () => $this->authority->authorize($this->actor)))
        ->toThrow(CapabilityUnavailable::class);
});

it('cannot obtain authority with an unrecognized service credential', function (): void {
    $endpoint = $this->double->endpoint();
    $authority = new HttpPrivacyReviewAuthority(new WireClient($this->catalog, new OwnerEndpoint(
        'ai', 'identity', $endpoint->baseUrl, str_repeat('z', 32), testing: true,
    )), $this->tenant);
    expect(fn () => $this->tenant->runFor(new TenantKey('school', $this->school), fn () => $authority->authorize($this->actor)))
        ->toThrow(AuthorizationException::class);
});

it('selects the configured provider and names missing configuration', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(PrivacyReviewAuthority::class))->toBeInstanceOf(HttpPrivacyReviewAuthority::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(PrivacyReviewAuthority::class))->toBeInstanceOf(IdentityPrivacyReviewAuthority::class)
        ->and(fn () => app(PrivacyReviewAuthority::class)->authorize($this->actor))->toThrow(CapabilityUnavailable::class);
});
