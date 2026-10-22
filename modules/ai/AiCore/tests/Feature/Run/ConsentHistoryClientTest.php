<?php

declare(strict_types=1);

use AiCore\Application\Ports\Identity\ConsentHistory;
use AiCore\Infrastructure\Clients\Identity\HttpConsentHistory;
use AiCore\Infrastructure\Clients\Identity\IdentityConsents;
use AiCore\Infrastructure\Unavailable\IdentityConsentHistory;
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
        sys_get_temp_dir().'/edufy-wire-'.getenv('TEST_RUN_ID').'/ai-history-'.bin2hex(random_bytes(4)), $autoload))->start();
    $this->history = new HttpConsentHistory(new IdentityConsents(new WireClient($catalog, $this->double->endpoint())));
    $this->student = '01920000-0000-7000-8000-000000000001';
    $this->record = ['id' => '01920000-0000-7000-8000-000000000002', 'actor_id' => '01920000-0000-7000-8000-000000000003',
        'student_id' => $this->student, 'type' => 'ai_behavior_analysis', 'school_id' => null,
        'policy_version' => 'v1', 'granted' => false, 'granted_at' => '2026-10-16T00:00:00Z'];
});

function aiRevocations(array $revocations): array
{
    return ['identity.consent.read' => ['scenario' => 'success', 'data' => ['result' => ['consents' => [['type' => 'ai_behavior_analysis', 'current' => null]], 'revocations' => $revocations]]]];
}

afterEach(function (): void {
    $this->double->stop();
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
});

it('preserves owner revocation evidence and distinguishes an empty history', function (): void {
    $this->double->plan(aiRevocations([$this->record]));
    $records = $this->history->revocations($this->student, 'ai_behavior_analysis', null);
    expect($records)->toHaveCount(1)->and($records[0]->id)->toBe($this->record['id'])->and($records[0]->granted)->toBeFalse();
    $this->double->plan(aiRevocations([]));
    expect($this->history->revocations($this->student, 'ai_behavior_analysis', null))->toBe([]);
});

it('refuses a different subject purpose school or a grant in a revocation list', function (string $field, mixed $value): void {
    $this->double->plan(aiRevocations([array_replace($this->record, [$field => $value])]));
    expect(fn () => $this->history->revocations($this->student, 'ai_behavior_analysis', null))->toThrow(CapabilityUnavailable::class);
})->with([['student_id', '01920000-0000-7000-8000-000000000099'], ['type', 'another_purpose'], ['school_id', '01920000-0000-7000-8000-000000000099'], ['granted', true]]);

it('never interprets an owner failure as no revocation', function (): void {
    $this->double->plan(['identity.consent.read' => ['scenario' => 'unavailable']]);
    expect(fn () => $this->history->revocations($this->student, 'ai_behavior_analysis', null))->toThrow(CapabilityUnavailable::class);
});

it('binds the configured history client and keeps an explicit refusal otherwise', function (): void {
    $endpoint = $this->double->endpoint();
    putenv('AI_IDENTITY_URL='.$endpoint->baseUrl);
    putenv('AI_IDENTITY_CREDENTIAL='.substr($endpoint->authorization(), 7));
    expect(app(ConsentHistory::class))->toBeInstanceOf(HttpConsentHistory::class);
    putenv('AI_IDENTITY_URL');
    putenv('AI_IDENTITY_CREDENTIAL');
    expect(app(ConsentHistory::class))->toBeInstanceOf(IdentityConsentHistory::class);
});
