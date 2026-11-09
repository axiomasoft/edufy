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
use Identity\Application\Principals\ValidateActorCredential;
use Identity\Application\Sessions\IdentityAudience;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Application\Users\MergeDuplicateAccounts;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\ActorCredential;
use Identity\Domain\Models\LoginSession;
use Identity\Domain\Models\User;
use Identity\Infrastructure\Principals\LocalPrincipalDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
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

    public function test_cookie_session_and_actor_credential_deny_at_the_same_exact_expiry_boundary(): void
    {
        $user = User::factory()->create();
        $login = $this->loginAttempt($user->email, 'password')->assertOk();
        foreach ($login->headers->getCookies() as $cookie) {
            $this->withUnencryptedCookies([$cookie->getName() => $cookie->getValue()]);
        }
        $session = LoginSession::query()->where('account_id', $user->id)->sole();
        // Keep Laravel's browser-session lifetime outside this owner-session boundary test.
        $session->forceFill(['expires_at' => now()->addSeconds(10)->startOfSecond()])->save();
        $deadline = $session->expires_at;
        $credential = null;
        $this->travelTo($deadline->subMicrosecond(), function () use ($user, $session, &$credential): void {
            $this->assertNotNull(app(IdentitySessionGate::class)->current($session->id, $user->id));
            $this->get('/identity/session')->assertOk()->assertJsonPath('account_id', $user->id);
            $credential = $this->exchange('community')['actor_credential'];
            $this->assertSame(200, $this->validateCredential($credential, 'community'));
        });
        $this->travelTo($deadline, function () use ($user, $session, &$credential): void {
            $this->assertNull(app(IdentitySessionGate::class)->current($session->id, $user->id));
            $this->get('/identity/session')->assertStatus(401);
            $this->assertNull(app(ExchangeActorCredential::class)->execute($session, 'community'));
            $this->assertSame(403, $this->validateCredential($credential, 'community'));
        });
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

    public function test_scoped_school_exchange_records_owner_permissions_without_creating_ai_authority(): void
    {
        $user = User::factory()->create();
        $school = $this->uuid(51);
        $policy = $this->permissionAuthority($user->id, $school);
        $this->login($user);
        $source = $this->scopedExchange($school);
        $row = ActorCredential::query()->sole();
        self::assertEquals(['school_id' => $school, 'permissions' => ['app.contingent.documents.read'], 'operations' => []], $row->authorization);
        self::assertNull($row->source_credential_id);
        self::assertSame(200, $this->contextualValidation($source, 'school', $school));
        self::assertSame(403, $this->validateCredential($source, 'school'));
        self::assertSame(403, $this->contextualValidation($source, 'school', $this->uuid(52)));
        self::assertSame(403, $this->contextualValidation($source, 'ai', $school, 'ai.runs.request'));
        self::assertSame(403, $this->forwardedExchange($source));
        $body = $this->scopedExchangeBody($school);
        $body['scope']['id'] = $this->uuid(52);
        self::assertSame(403, $this->exchangeEnvelope($body));
        $body['scope']['id'] = $school;
        $body['payload']['audience'] = 'ai';
        self::assertSame(403, $this->exchangeEnvelope($body));
        $body['payload']['audience'] = 'school';
        $body['payload']['permissions'] = ['app.contingent.vetting.review'];
        self::assertSame(403, $this->exchangeEnvelope($body));
        $body['payload']['permissions'] = ['app.contingent.documents.read'];
        $policy->allowed = false;
        self::assertSame(403, $this->exchangeEnvelope($body));
        self::assertSame(403, $this->contextualValidation($source, 'school', $school));
        $policy->unavailable = true;
        self::assertSame(503, $this->exchangeEnvelope($body));
        self::assertSame(503, $this->contextualValidation($source, 'school', $school));
        self::assertSame(1, ActorCredential::query()->count());
        self::assertSame(0, DB::table('idt_wire_commands')->count());
        self::assertStringNotContainsString($source, json_encode($row->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public function test_constrained_validation_enforces_school_operation_and_source_permission_ceiling(): void
    {
        [$source, $derived, $secret, $school] = $this->constrainedFixture();
        self::assertSame(200, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
        $facts = app(ValidateActorCredential::class)->execute($secret, 'ai', $school, 'ai.runs.request');
        self::assertSame($source->account_id, $facts['account_id']);
        self::assertSame('delegated_ai', $facts['credential_type']);
        self::assertSame($school, $facts['school_id']);
        self::assertSame('ai.runs.request', $facts['operation']);
        foreach ([[null, null], [$school, null], [$this->uuid(52), 'ai.runs.request'], [$school, 'ai.runs.read'], [$school, 'ai.runs.decide']] as [$tenant, $operation]) {
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $tenant, $operation));
        }
        self::assertSame(403, $this->contextualValidation('forged', 'ai', $school, 'ai.runs.request'));
        self::assertSame(403, $this->contextualValidation($secret, 'school', $school, 'ai.runs.request'));
        $original = $derived->getAttributes();
        foreach ([
            ['authorization' => [...$derived->authorization, 'permissions' => ['app.contingent.vetting.review']]],
            ['authorization' => [...$derived->authorization, 'permissions' => [['forged']]]],
            ['authorization' => [...$derived->authorization, 'operations' => ['*', 'ai.runs.request']]],
            ['authorization' => [...$derived->authorization, 'operations' => []]],
            ['source_credential_id' => null],
            ['source_credential_id' => $this->uuid(99)],
            ['expires_at' => $source->expires_at->addSecond()],
            ['session_id' => 'another-session'],
            ['session_revision' => $source->session_revision + 1],
            ['principal_revision' => $source->principal_revision + 1],
        ] as $mutation) {
            $derived->forceFill($mutation)->save();
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'), json_encode(array_keys($mutation)));
            $derived->setRawAttributes($original)->save();
        }
        $legacy = $this->exchange('ai');
        self::assertSame(200, $this->validateCredential($legacy['actor_credential'], 'ai'));
        self::assertSame(200, $this->contextualValidation($legacy['actor_credential'], 'ai', $school, 'ai.runs.request'));
    }

    public function test_legacy_ai_session_validation_identifies_authentication_without_attesting_scope(): void
    {
        $this->login(User::factory()->create());
        $legacy = $this->exchange('ai')['actor_credential'];
        $original = app(ValidateActorCredential::class)->execute($legacy, 'ai');
        self::assertSame(['account_id', 'session_revision', 'principal_revision', 'expires_at'], array_keys($original));
        foreach (['ai.runs.request', 'ai.runs.read', 'ai.runs.decide'] as $operation) {
            self::assertSame(200, $this->contextualValidation($legacy, 'ai', $this->uuid(51), $operation));
            $facts = app(ValidateActorCredential::class)->execute($legacy, 'ai', $this->uuid(51), $operation);
            self::assertSame('legacy_session', $facts['credential_type']);
            self::assertArrayNotHasKey('school_id', $facts);
            self::assertArrayNotHasKey('operation', $facts);
            unset($facts['credential_type']);
            self::assertSame($original, $facts);
        }
        self::assertSame(403, $this->contextualValidation($legacy, 'ai', $this->uuid(51)));
        self::assertSame(403, $this->contextualValidation($legacy, 'school', $this->uuid(51)));
    }

    public function test_delegated_credentials_never_validate_as_legacy_when_scope_or_source_is_malformed(): void
    {
        [$source, $child, $secret, $school] = $this->constrainedFixture();
        $original = $child->getAttributes();
        foreach ([
            ['authorization' => null],
            ['authorization' => []],
            ['authorization' => ['school_id' => $school]],
            ['source_credential_id' => null],
            ['source_credential_id' => $this->uuid(99)],
        ] as $mutation) {
            $child->forceFill($mutation)->save();
            self::assertSame(403, $this->validateCredential($secret, 'ai'));
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
            $child->setRawAttributes($original)->save();
        }
        // JSON null decodes like SQL NULL, but is not authenticated legacy provenance.
        DB::table('idt_actor_credentials')->where('id', $child->id)->update(['authorization' => 'null', 'source_credential_id' => null]);
        self::assertSame(403, $this->validateCredential($secret, 'ai'));
        self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
    }

    public function test_constrained_validation_preserves_online_source_session_and_principal_revocation(): void
    {
        [$source, $derived, $secret, $school, $policy] = $this->constrainedFixture();
        $original = $source->getAttributes();
        foreach ([['revoked_at' => now()], ['expires_at' => now()], ['source_credential_id' => $derived->id],
            ['authorization' => [...$source->authorization, 'school_id' => $this->uuid(52)]],
            ['authorization' => [...$source->authorization, 'permissions' => []]],
            ['authorization' => null], ['session_revision' => 2], ['principal_revision' => 2],
            ['account_id' => User::factory()->create()->id]] as $mutation) {
            $source->forceFill($mutation)->save();
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
            $source->setRawAttributes($original)->save();
        }
        $session = LoginSession::query()->findOrFail($source->session_id);
        foreach ([['revoked_at' => now()], ['expires_at' => now()], ['revision' => 2], ['audience' => 'school']] as $mutation) {
            $values = $session->getAttributes();
            $session->forceFill($mutation)->save();
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
            $session->setRawAttributes($values)->save();
        }
        $user = User::query()->findOrFail($source->account_id);
        foreach ([['blocked_at' => now()], ['principal_revision' => 2], ['deleted_at' => now()]] as $mutation) {
            $values = $user->getAttributes();
            $user->forceFill($mutation)->save();
            self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
            $user->setRawAttributes($values)->save();
        }
        $policy->allowed = false;
        self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
        $policy->unavailable = true;
        self::assertSame(503, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
        $policy->unavailable = false;
        $policy->allowed = true;
        $policy->duringRead = fn () => $source->forceFill(['revoked_at' => now()])->save();
        self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
        $source->delete();
        self::assertSame(403, $this->contextualValidation($secret, 'ai', $school, 'ai.runs.request'));
    }

    /** The AI child is a storage fixture, never an exposed or policy-authorized delegation issuer. */
    private function constrainedFixture(): array
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $school = $this->uuid(51);
        $policy = $this->permissionAuthority($user->id, $school);
        $this->login($user);
        $secret = $this->scopedExchange($school);
        $source = ActorCredential::query()->where('credential_hash', hash('sha256', $secret))->sole();
        $childSecret = bin2hex(random_bytes(32));
        $child = $source->replicate()->forceFill(['credential_hash' => hash('sha256', $childSecret), 'audience' => 'ai', 'created_at' => $source->created_at,
            'source_credential_id' => $source->id,
            'authorization' => [...$source->authorization, 'operations' => ['ai.runs.request']]]);
        $child->save();

        return [$source, $child, $childSecret, $school, $policy];
    }

    private function permissionAuthority(string $actor, string $school): object
    {
        $policy = new class($actor, $school) implements SchoolPermissionReader
        {
            public bool $allowed = true;

            public bool $unavailable = false;

            public ?\Closure $duringRead = null;

            public function __construct(private string $actor, private string $school) {}

            public function roleFor(string $actorId, string $permission): ?string
            {
                self::assertContext($this->school);
                if ($this->unavailable) {
                    throw new CapabilityUnavailable('identity.school_permissions', 'school', 'test_unavailable');
                }
                $action = $this->duringRead;
                $this->duringRead = null;
                $action?->__invoke();

                return $this->allowed && $actorId === $this->actor && $permission === 'app.contingent.documents.read' ? 'director' : null;
            }

            private static function assertContext(string $school): void
            {
                Assert::assertSame($school, app(TenantContext::class)->key()->id);
            }
        };
        app()->instance(SchoolPermissionReader::class, $policy);

        return $policy;
    }

    private function scopedExchangeBody(string $school): array
    {
        $body = json_decode($this->body('identity.principals.exchange', 'school', null), true, flags: JSON_THROW_ON_ERROR);
        $body['scope'] = ['type' => 'school', 'owner' => 'identity', 'id' => $school, 'purpose' => 'principals.exchange'];
        $body['payload'] += ['school_id' => $school, 'permissions' => ['app.contingent.documents.read']];

        return $body;
    }

    private function scopedExchange(string $school): string
    {
        app()->instance('identity.wire.session', ['id' => session()->getId(), 'account_id' => session('identity_account_id')]);
        $response = $this->kernel()->handle('POST', '/internal/v1/principals/exchange', ['authorization' => 'Bearer '.$this->secret],
            json_encode($this->scopedExchangeBody($school), JSON_THROW_ON_ERROR));
        self::assertSame(200, $response->status, json_encode($response->body));

        return ((array) ((array) $response->body['data'])['result'])['actor_credential'];
    }

    private function contextualValidation(string $secret, string $audience, ?string $school, ?string $operation = null): int
    {
        $body = json_decode($this->body('identity.principals.validate', $audience, $secret), true, flags: JSON_THROW_ON_ERROR);
        if ($school !== null) {
            $body['payload']['school_id'] = $school;
        }
        if ($operation !== null) {
            $body['payload']['operation'] = $operation;
        }

        return $this->kernel()->handle('POST', '/internal/v1/principals/validate', ['authorization' => 'Bearer '.$this->secret],
            json_encode($body, JSON_THROW_ON_ERROR))->status;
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
