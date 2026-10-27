<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\Auth\PrincipalResolver;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\DeferredEffect;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentityAudience;
use Identity\Application\Users\MergeDuplicateAccounts;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Principals\LocalPrincipalDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class PrincipalProtocolTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-caller-secret-value-32b';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('identity.wire.credentials', [[
            'caller' => 'caller',
            'sha256' => hash('sha256', $this->secret),
            'operations' => ['identity.principals.exchange', 'identity.principals.validate'],
            'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_cookie_login_is_audience_specific_and_rejects_actor_id_and_bad_sessions(): void
    {
        $user = User::factory()->create();
        $token = $this->get('/identity/csrf')->assertOk()->json('csrf_token');
        $this->assertIsString($token);

        $this->postJson('/identity/login', ['email' => $user->email, 'password' => 'password', 'actor_id' => $user->id])
            ->assertStatus(419);

        $this->withHeader('X-CSRF-TOKEN', $token)
            ->postJson('/identity/login', ['email' => $user->email, 'password' => 'password', 'actor_id' => (string) Str::uuid7()])
            ->assertOk()
            ->assertJsonPath('audience', IdentityAudience::NAME)
            ->assertJsonMissingPath('email');
        $this->assertSame(IdentityAudience::COOKIE, config('session.cookie'));
        $this->postJson('/internal/v1/principals/exchange', [])->assertStatus(419);

        $blocked = User::factory()->create();
        $blocked->forceFill(['blocked_at' => now()])->save();
        $this->loginAttempt($blocked->email, 'password')->assertStatus(401);

        $merged = User::factory()->create();
        $merged->forceFill(['merged_into_id' => $user->id, 'merged_at' => now()])->save();
        $this->loginAttempt($merged->email, 'password')->assertStatus(401);

        $deleted = User::factory()->create();
        $deleted->delete();
        $this->loginAttempt($deleted->email, 'password')->assertStatus(401);
    }

    public function test_exchange_and_validate_deny_forged_caller_actor_audience_and_stale_sessions(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $issued = $this->exchange('caller-audience');
        $this->assertArrayHasKey('actor_credential', $issued);
        $this->assertArrayNotHasKey('email', $issued);
        $this->assertSame(64, strlen((string) DB::table('idt_actor_credentials')->value('credential_hash')));
        $this->assertNull(DB::table('idt_actor_credentials')->where('credential_hash', $issued['actor_credential'])->value('id'));

        $this->kernel()->handle('POST', '/internal/v1/principals/validate', ['authorization' => 'Bearer forged-caller-secret-value-32'], $this->body('identity.principals.validate', 'caller-audience', $issued['actor_credential']))
            ->status === 401 || $this->fail('forged caller authenticated');
        $forged = $this->validateCredential('not-the-credential', 'caller-audience');
        $this->assertSame(403, $forged);
        $this->assertSame(403, $this->validateCredential($issued['actor_credential'], 'other-audience'));

        DB::table('idt_login_sessions')->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(403, $this->validateCredential($issued['actor_credential'], 'caller-audience'));
        DB::table('idt_login_sessions')->update(['expires_at' => now()->addHour(), 'revoked_at' => now(), 'revision' => 2]);
        $this->assertSame(403, $this->validateCredential($issued['actor_credential'], 'caller-audience'));

        $fresh = User::factory()->create();
        $this->login($fresh);
        $again = $this->exchange('caller-audience');
        $fresh->forceFill(['blocked_at' => now(), 'principal_revision' => $fresh->principal_revision + 1])->save();
        $this->assertSame(403, $this->validateCredential($again['actor_credential'], 'caller-audience'));

        $source = User::factory()->create();
        $this->login($source);
        $beforeMerge = $this->exchange('caller-audience');
        $target = User::factory()->create();
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => app(MergeDuplicateAccounts::class)->merge(
            User::factory()->create(['is_platform_admin' => true])->id,
            $source->id,
            $target->id,
            $source->id.':'.$target->id,
            'human-reviewed duplicate evidence',
        ));
        $this->assertSame(403, $this->validateCredential($beforeMerge['actor_credential'], 'caller-audience'));
    }

    public function test_deferred_effect_validates_again_and_identity_down_is_not_a_guest(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $issued = $this->exchange('caller-audience');
        $this->assertInstanceOf(LocalPrincipalDirectory::class, app(PrincipalDirectory::class));
        $this->assertSame($user->id, app(PrincipalDirectory::class)->validate($issued['actor_credential'], 'caller-audience')['account_id']);

        $calls = 0;
        $mock = new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $this->uuid(4), 'status' => 'done', 'revision' => null,
                'data' => ['result' => ['account_id' => $user->id, 'session_revision' => 1, 'principal_revision' => 1, 'expires_at' => '2026-10-10T00:01:00Z']],
            ], JSON_THROW_ON_ERROR)),
            new Response(403, ['Content-Type' => 'application/json'], json_encode([
                'code' => 'forbidden', 'operation_id' => $this->uuid(5), 'correlation_id' => $this->uuid(6),
                'retryable' => false, 'outcome' => 'not_applied', 'details' => [],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create(function ($request, array $options) use ($mock, &$calls) {
            $calls++;

            return $mock($request, $options);
        });
        $effect = new DeferredEffect(new PrincipalClient(new WireClient(
            new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('caller', 'identity', 'http://identity.test', $this->secret, true),
            WireClient::BUDGETS,
            new Client(['handler' => $stack, 'http_errors' => false]),
        )));
        $ran = false;
        $context = static fn (int $n, string $credential): CallContext => new CallContext(sprintf('01920000-0000-7000-8000-%012d', $n), sprintf('01920000-0000-7000-8000-%012d', $n + 10), [
            'type' => 'person', 'owner' => 'identity', 'id' => $user->id, 'purpose' => 'principals.validate',
        ], $credential);
        $effect->run('caller-audience', $context(4, $issued['actor_credential']), function () use (&$ran): string {
            $ran = true;

            return 'applied';
        });
        $this->assertTrue($ran);
        DB::table('idt_login_sessions')->update(['revoked_at' => now(), 'revision' => DB::raw('revision + 1')]);
        $this->assertNull(app(PrincipalDirectory::class)->validate($issued['actor_credential'], 'caller-audience'));
        $second = $effect->run('caller-audience', $context(5, $issued['actor_credential']), function (): string {
            $this->fail('revoked credential still authorized the effect');
        });
        $this->assertTrue($second->denied());
        $this->assertSame(2, $calls);

        $this->app->offsetUnset(PrincipalDirectory::class);
        try {
            app(PrincipalResolver::class)->resolve();
            $this->fail('unreachable identity authenticated a guest');
        } catch (CapabilityUnavailable $e) {
            $this->assertSame('identity_unreachable', $e->reason);
        }
    }

    public function test_school_credential_exchange_is_denied_even_with_a_live_login_session(): void
    {
        $user = User::factory()->create();
        $this->login($user);
        $source = $this->exchange('school');

        $this->assertSame(200, $this->validateCredential($source['actor_credential'], 'school'));
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'ai'));
        // A valid source and an authenticated cookie still prove no tenant or
        // permission ceiling. Never replace the forwarded actor with the cookie.
        $this->assertSame(403, $this->forwardedExchange($source['actor_credential']));
        $this->assertDatabaseCount('idt_actor_credentials', 1);
        $this->assertDatabaseCount('idt_wire_commands', 0);
        $this->assertSame(0, DB::table('idt_actor_credentials')->where('audience', 'ai')->count());
        $this->assertNotSame($source['actor_credential'], DB::table('idt_actor_credentials')->value('credential_hash'));
    }

    public function test_forwarded_school_credentials_never_replace_a_missing_login_session(): void
    {
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        app()->instance('identity.wire.session', ['id' => null, 'account_id' => null]);

        $this->assertSame(403, $this->forwardedExchange($source['actor_credential']));
        $this->assertSame(403, $this->forwardedExchange('forged-school-credential'));
        // Reuse the same operation ID after revocation: no stored success can
        // bypass the current session checks or yield a retained plaintext token.
        DB::table('idt_login_sessions')->update(['revoked_at' => now(), 'revision' => DB::raw('revision + 1')]);
        $this->assertSame(403, $this->forwardedExchange($source['actor_credential']));
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        $this->assertDatabaseCount('idt_actor_credentials', 1);
        $this->assertDatabaseCount('idt_wire_commands', 0);
    }

    public function test_exchange_rejects_foreign_actor_tenant_and_target_audience_claims(): void
    {
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        $foreignActor = User::factory()->create();
        $body = json_decode($this->body('identity.principals.exchange', 'ai', $source['actor_credential']), true, flags: JSON_THROW_ON_ERROR);
        $body['scope']['id'] = $foreignActor->id;
        $this->assertSame(403, $this->exchangeEnvelope($body));
        $body['scope'] = ['type' => 'school', 'owner' => 'identity', 'id' => $this->uuid(99), 'purpose' => 'principals.exchange'];
        $this->assertSame(403, $this->exchangeEnvelope($body));
        $body['payload']['audience'] = 'government';
        $this->assertSame(403, $this->exchangeEnvelope($body));
        $body['payload'] = ['audience' => 'ai', 'actor_id' => $foreignActor->id, 'school_id' => $this->uuid(99)];
        $this->assertSame(422, $this->exchangeEnvelope($body));
        $this->assertDatabaseCount('idt_actor_credentials', 1);
    }

    public function test_exchange_requires_an_explicit_authenticated_machine_operation_grant(): void
    {
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        $body = json_decode($this->body('identity.principals.exchange', 'ai', null), true, flags: JSON_THROW_ON_ERROR);
        foreach ([['identity.principals.validate'], ['*']] as $operations) {
            config()->set('identity.wire.credentials', [[
                'caller' => 'school', 'sha256' => hash('sha256', $this->secret), 'operations' => $operations, 'testing' => true,
            ]]);
            $this->app->forgetInstance(WireKernel::class);
            $this->assertSame(403, $this->exchangeEnvelope($body));
            $body['actor_credential'] = $source['actor_credential'];
            $this->assertSame(403, $this->exchangeEnvelope($body));
            $body['actor_credential'] = null;
        }
        $this->assertSame(401, $this->kernel()->handle('POST', '/internal/v1/principals/exchange', [
            'authorization' => 'Bearer forged-machine-credential-value-32',
        ], json_encode($body, JSON_THROW_ON_ERROR))->status);
        $this->assertDatabaseCount('idt_actor_credentials', 1);
    }

    public function test_validation_rejects_expired_revoked_and_forged_school_credentials(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        $this->assertSame(403, $this->validateCredential('forged-school-credential', 'school'));
        DB::table('idt_actor_credentials')->update(['expires_at' => now()]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        $this->assertSame(403, $this->forwardedExchange($source['actor_credential']));
        DB::table('idt_actor_credentials')->update(['expires_at' => now()->subSecond()]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        DB::table('idt_actor_credentials')->update(['expires_at' => now()->addMinute(), 'revoked_at' => now()]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        $this->assertSame(403, $this->forwardedExchange($source['actor_credential']));
        $this->assertDatabaseCount('idt_actor_credentials', 1);
    }

    public function test_validation_binds_the_credential_to_its_session_actor_and_identity_audience(): void
    {
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        $originalActor = session('identity_account_id');
        $foreignActor = User::factory()->create();
        // Reusing a session ID with another canonical account and the same
        // revision must not authenticate the original credential's account.
        DB::table('idt_login_sessions')->update(['account_id' => $foreignActor->id]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        DB::table('idt_login_sessions')->update(['account_id' => $originalActor, 'audience' => 'school']);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        DB::table('idt_login_sessions')->update(['audience' => IdentityAudience::NAME]);
        $this->assertSame(200, $this->validateCredential($source['actor_credential'], 'school'));
    }

    public function test_validation_rejects_session_expiry_and_revision_changes_at_the_boundary(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->login(User::factory()->create());
        $source = $this->exchange('school');
        DB::table('idt_login_sessions')->update(['expires_at' => now()]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        DB::table('idt_login_sessions')->update(['expires_at' => now()->addMinute(), 'revision' => 2]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
        DB::table('idt_login_sessions')->update(['revision' => 1, 'revoked_at' => now()]);
        $this->assertSame(403, $this->validateCredential($source['actor_credential'], 'school'));
    }

    public function test_session_exchange_preserves_actor_and_caps_credential_lifetime(): void
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $this->login($user);
        DB::table('idt_login_sessions')->update(['expires_at' => now()->addSeconds(10)]);
        $issued = $this->exchange('school');
        $this->assertSame(now()->addSeconds(10)->utc()->format('Y-m-d\TH:i:s\Z'), $issued['expires_at']);
        $this->assertSame($user->id, DB::table('idt_actor_credentials')->value('account_id'));
        $this->assertSame(200, $this->validateCredential($issued['actor_credential'], 'school'));
        $session = LoginSession::query()->firstOrFail();
        $session->forceFill(['expires_at' => now()])->save();
        $this->assertNull(app(ExchangeActorCredential::class)->execute($session, 'ai'));
        $this->assertDatabaseCount('idt_actor_credentials', 1);
    }

    private function forwardedExchange(string $credential): int
    {
        return $this->exchangeEnvelope(json_decode($this->body('identity.principals.exchange', 'ai', $credential), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $body */
    private function exchangeEnvelope(array $body): int
    {
        return $this->kernel()->handle('POST', '/internal/v1/principals/exchange', [
            'authorization' => 'Bearer '.$this->secret,
        ], json_encode($body, JSON_THROW_ON_ERROR))->status;
    }

    private function login(User $user): void
    {
        $this->loginAttempt($user->email, 'password')->assertOk();
    }

    private function loginAttempt(string $email, string $password): TestResponse
    {
        $token = $this->get('/identity/csrf')->json('csrf_token');

        return $this->withHeader('X-CSRF-TOKEN', $token)
            ->postJson('/identity/login', ['email' => $email, 'password' => $password]);
    }

    /** @return array{actor_credential: string, expires_at: string} */
    private function exchange(string $audience): array
    {
        app()->instance('identity.wire.session', [
            'id' => session()->getId(),
            'account_id' => session('identity_account_id'),
        ]);
        $response = $this->kernel()->handle('POST', '/internal/v1/principals/exchange', [
            'authorization' => 'Bearer '.$this->secret,
        ], $this->body('identity.principals.exchange', $audience, null));
        $this->assertSame(200, $response->status, json_encode($response->body));
        $data = $response->body['data'];
        $result = is_object($data) ? $data->result : $data['result'];
        /** @var array{actor_credential: string, expires_at: string} $result */
        $result = (array) $result;

        return $result;
    }

    private function validateCredential(string $credential, string $audience): int
    {
        return $this->kernel()->handle('POST', '/internal/v1/principals/validate', [
            'authorization' => 'Bearer '.$this->secret,
        ], $this->body('identity.principals.validate', $audience, $credential))->status;
    }

    private function body(string $operation, string $audience, ?string $credential): string
    {
        return json_encode([
            'operation_id' => $this->uuid(7),
            'correlation_id' => $this->uuid(8),
            'causation_id' => null,
            'actor_credential' => $credential,
            'scope' => ['type' => 'person', 'owner' => 'identity', 'id' => $this->uuid(9), 'purpose' => 'principals.validate'],
            'reason' => null,
            'payload' => ['audience' => $audience],
        ], JSON_THROW_ON_ERROR);
    }

    private function kernel(): WireKernel
    {
        return $this->app->make(WireKernel::class);
    }

    private function uuid(int $n): string
    {
        return sprintf('01920000-0000-7000-8000-%012d', $n);
    }
}
