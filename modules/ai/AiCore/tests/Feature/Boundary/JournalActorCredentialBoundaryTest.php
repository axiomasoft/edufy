<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Ports\Identity\ActorPrincipal;
use AiCore\Contracts\LlmPort;
use AiCore\Domain\Enums\AiTaskStatus;
use AiCore\Domain\Models\AiTask;
use AiCore\Infrastructure\Clients\Identity\HttpActorPrincipal;
use AiCore\Tests\Support\AiWireFixture;
use AiCore\Tests\Support\CommerceEntitlements;
use AiCore\Tests\Support\CommittedRunDatabase;
use AiCore\Tests\Support\ErasureRequests;
use AiCore\Tests\Support\InteractiveWorld;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Real Identity credentials and HTTP validation; no replacement principal can hide an audience mismatch. */
final class JournalActorCredentialBoundaryTest extends ServiceTestCase
{
    use AiWireFixture, CommittedRunDatabase;

    private OwnerApplications $owners;

    private WireClient $identity;

    private array $credentials;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWire();
        ErasureRequests::bind();
        InteractiveWorld::world()->enroll($this->school, $this->actor);
        $this->owners = new OwnerApplications;
        $this->credentials = $this->identityFixture('issue');
        $secret = bin2hex(random_bytes(24));
        $url = $this->owners->serve('identity', array_map(static fn (string $caller): array => [
            'caller' => $caller, 'sha256' => hash('sha256', $secret), 'testing' => true,
            'operations' => ['identity.principals.validate', 'identity.principals.exchange'],
        ], ['school', 'ai']));
        $this->identity = new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('ai', 'identity', $url, $secret, testing: true));
        app()->instance(ActorPrincipal::class, new HttpActorPrincipal($this->identity));
        config(['aicore.wire.credentials.0.operations' => ['ai.runs.request', 'ai.runs.read', 'ai.runs.decide']]);
        $llm = Mockery::mock(LlmPort::class);
        $llm->shouldNotReceive('complete');
        app()->instance(LlmPort::class, $llm);
    }

    protected function tearDown(): void
    {
        $this->owners?->stop();
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_school_credential_is_valid_only_for_school_and_cannot_exchange_without_identity_session(): void
    {
        $client = new PrincipalClient($this->identity);
        $context = fn (string $purpose): CallContext => new CallContext(CallContext::uuid(), CallContext::uuid(), [
            'type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $purpose,
        ], $this->credentials['school']);
        $school = $client->validate('school', $context('principals.validate'));
        self::assertTrue($school->allowed);
        self::assertSame($this->actor, $school->facts['account_id']);
        self::assertTrue($client->validate('ai', $context('principals.validate'))->denied());
        // Even an allowlisted service and valid actor token cannot substitute for Identity's browser session.
        self::assertTrue($client->exchange('ai', $context('principals.exchange'))->denied());
        self::assertSame(4, $this->identityFixture('count')['credentials']);
    }

    public function test_homework_owner_rejects_school_missing_expired_forged_and_mismatched_actor_credentials_before_admission(): void
    {
        $body = $this->homework();
        foreach ([$this->credentials['school'], $this->credentials['expired'], '', 'forged-ai-credential'] as $credential) {
            $this->wire('runs.request', ['request' => $body], credential: $credential)->assertClientError();
        }
        $this->wire('runs.request', ['request' => [...$body, 'initiated_by' => (string) Str::uuid7()]],
            credential: $this->credentials['ai'])->assertForbidden();
        $this->wire('runs.request', ['request' => $body], credential: $this->credentials['ai'], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => (string) Str::uuid7(), 'purpose' => 'runs.request',
        ])->assertForbidden();
        self::assertSame(0, DB::table('ai_run_request_admissions')->count());
        self::assertSame(0, DB::table('ai_wire_commands')->count());
        $this->scope(fn () => self::assertSame(0, AiTask::query()->count()));
    }

    public function test_legacy_ai_session_credentials_admit_and_replay_homework_but_expiry_still_denies(): void
    {
        $operation = (string) Str::uuid7();
        $body = $this->homework();
        $first = $this->wire('runs.request', ['request' => $body], $operation, $this->credentials['ai'])->assertAccepted();
        $this->wire('runs.request', ['request' => $body], $operation, $this->credentials['renewed'])
            ->assertAccepted()->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        $this->wire('runs.request', ['request' => [...$body, 'input' => ['content_text' => 'Changed']]],
            $operation, $this->credentials['ai'])->assertConflict();
        $this->identityFixture('expire_ai');
        $this->wire('runs.request', ['request' => $body], $operation, $this->credentials['ai'])->assertForbidden();
        $this->scope(fn () => self::assertSame(1, AiTask::query()->count()));
        self::assertSame(1, DB::table('ai_run_request_admissions')->count());
        self::assertSame(1, DB::table('ai_wire_commands')->count());
        $stored = json_encode([DB::table('ai_run_request_admissions')->get(), DB::table('ai_wire_commands')->get()], JSON_THROW_ON_ERROR);
        foreach ($this->credentials as $credential) {
            self::assertStringNotContainsString($credential, $stored);
        }
    }

    public function test_legacy_ai_session_credentials_preserve_read_decide_tenant_and_revocation_checks(): void
    {
        $task = $this->task();
        $foreign = $this->task(['initiated_by' => '01920000-0000-7000-8000-0000000000b2']);
        $read = ['task_ids' => [$task->id], 'include' => ['status']];
        $this->wire('runs.read', $read, credential: $this->credentials['ai'])->assertOk();
        $this->wire('runs.read', ['task_ids' => [$task->id, $foreign->id], 'include' => ['status']],
            credential: $this->credentials['ai'])->assertForbidden()->assertJsonMissingPath('data');
        $this->wire('runs.read', $read, credential: $this->credentials['ai'], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => (string) Str::uuid7(), 'purpose' => 'runs.read',
        ])->assertNotFound();
        $this->decide($foreign, 'cancel', credential: $this->credentials['ai'])->assertForbidden();
        $operation = (string) Str::uuid7();
        $first = $this->decide($task, 'cancel', $operation, $this->credentials['ai'])->assertOk();
        $this->decide($task, 'cancel', $operation, $this->credentials['renewed'])->assertOk()
            ->assertHeader('Edufy-Idempotent-Replay', 'true')->assertExactJson($first->json());
        $this->identityFixture('revoke_session');
        $this->wire('runs.read', $read, credential: $this->credentials['ai'])->assertForbidden();
        $this->decide($task, 'cancel', $operation, $this->credentials['renewed'])->assertForbidden();
        $this->scope(fn () => self::assertSame(AiTaskStatus::Cancelled, $task->refresh()->status));
        self::assertSame(1, DB::table('ai_wire_commands')->count());
    }

    public function test_legacy_ai_session_authentication_does_not_bypass_membership_consent_or_entitlement(): void
    {
        $world = InteractiveWorld::world();
        $student = (string) Str::uuid7();
        $body = [...$this->homework(), 'student_id' => $student];
        $this->wire('runs.request', ['request' => $body], credential: $this->credentials['ai'])->assertForbidden();
        $world->consent($this->actor, $student, $this->school, 'personal_data');
        app(CommerceEntitlements::class)->disable($this->school, $body['agent_code']);
        $this->wire('runs.request', ['request' => $body], credential: $this->credentials['ai'])->assertForbidden();
        $foreign = (string) Str::uuid7();
        $this->wire('runs.request', ['request' => [...$body, 'school_id' => $foreign]], credential: $this->credentials['ai'], scope: [
            'type' => 'school', 'owner' => 'ai', 'id' => $foreign, 'purpose' => 'runs.request',
        ])->assertForbidden();
        $this->scope(fn () => self::assertSame(0, AiTask::query()->count()));
        self::assertSame(0, DB::table('ai_wire_commands')->count());
    }

    public function test_real_identity_never_downgrades_malformed_delegated_credentials_to_legacy_ai(): void
    {
        $body = $this->homework();
        foreach (['missing_authorization', 'missing_source', 'empty_authorization', 'json_null_authorization'] as $state) {
            $this->identityFixture($state);
            $this->wire('runs.request', ['request' => $body], credential: $this->credentials['ai'])->assertForbidden();
        }
        $this->scope(fn () => self::assertSame(0, AiTask::query()->count()));
        self::assertSame(0, DB::table('ai_run_request_admissions')->count());
        self::assertSame(0, DB::table('ai_wire_commands')->count());
    }

    private function homework(): array
    {
        return ['agent_code' => 'homework_check', 'school_id' => $this->school,
            'input' => ['assignment_description' => 'Fractions', 'content_text' => 'One half', 'answers' => null],
            'subject_type' => 'jrn_submissions', 'subject_id' => (string) Str::uuid7(), 'initiated_by' => $this->actor];
    }

    /** Owner setup runs in an independent Identity app under identity_runtime, never the AI connection. */
    private function identityFixture(string $action): array
    {
        $root = dirname(__DIR__, 6);
        $runtime = json_decode(getenv('EDUFY_TEST_RUNTIME_APPS'), true, flags: JSON_THROW_ON_ERROR)['identity'];
        $env = array_replace(getenv(), ['EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_APP' => $root.'/apps/identity',
            'DB_USERNAME' => $runtime['username'], 'DB_PASSWORD' => $runtime['password'], 'DB_SCHEMA' => 'identity',
            'EDUFY_TEST_DB_OWNER' => $runtime['database_owner'], 'EDUFY_TEST_DATABASE' => 'guarded']);
        $script = <<<'OWNER'
require $argv[1].'/tools/testing/OwnerApplications.php';
\Edufy\Tools\Testing\OwnerApplications::boot('identity');
app(\Edufy\Kernel\Tenancy\TenantContext::class)->runFor(\Edufy\Kernel\Tenancy\TenantKey::platform(), function () use ($argv): void {
    if ($argv[2] === 'count') {
        echo json_encode(['credentials' => \Identity\Domain\Models\ActorCredential::query()->where('account_id', $argv[3])->count()]);
        return;
    }
    if ($argv[2] === 'expire_ai') {
        $count = \Identity\Domain\Models\ActorCredential::query()->where('account_id', $argv[3])->where('audience', 'ai')
            ->update(['expires_at' => now()->subMinute()]);
        echo json_encode(['expired' => $count]);
        return;
    }
    if ($argv[2] === 'revoke_session') {
        $count = \Identity\Domain\Models\LoginSession::query()->where('account_id', $argv[3])->update(['revoked_at' => now()]);
        echo json_encode(['revoked' => $count]);
        return;
    }
    if (in_array($argv[2], ['missing_authorization', 'missing_source', 'empty_authorization', 'json_null_authorization'], true)) {
        $source = \Identity\Domain\Models\ActorCredential::query()->where('account_id', $argv[3])->where('audience', 'school')->sole();
        $changes = match ($argv[2]) {
            'missing_authorization' => ['authorization' => null, 'source_credential_id' => $source->id],
            'missing_source' => ['authorization' => json_encode(['school_id' => $argv[4], 'permissions' => ['app.contingent.documents.read'], 'operations' => ['ai.runs.request']]), 'source_credential_id' => null],
            'empty_authorization' => ['authorization' => '{}', 'source_credential_id' => $source->id],
            'json_null_authorization' => ['authorization' => 'null', 'source_credential_id' => null],
        };
        $count = \Illuminate\Support\Facades\DB::table('idt_actor_credentials')->where('account_id', $argv[3])->where('audience', 'ai')->update($changes);
        echo json_encode(['changed' => $count]);
        return;
    }
    \Identity\Domain\Models\ActorCredential::query()->where('account_id', $argv[3])->delete();
    $user = \Identity\Domain\Models\User::query()->findOrFail($argv[3]);
    $session = app(\Identity\Application\Sessions\IdentitySessionGate::class)->open($user, bin2hex(random_bytes(20)), 60);
    $credentials = [];
    foreach (['school' => 'school', 'ai' => 'ai', 'renewed' => 'ai', 'expired' => 'ai'] as $name => $audience) {
        $issued = app(\Identity\Application\Principals\ExchangeActorCredential::class)->execute($session, $audience);
        $credentials[$name] = $issued['actor_credential'];
    }
    \Identity\Domain\Models\ActorCredential::query()->where('credential_hash', hash('sha256', $credentials['expired']))
        ->update(['expires_at' => now()->subMinute()]);
    echo json_encode($credentials, JSON_THROW_ON_ERROR);
});
OWNER;
        $process = new Process([PHP_BINARY, '-r', $script, $root, $action, $this->actor, $this->school], $root, $env, timeout: 30);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
