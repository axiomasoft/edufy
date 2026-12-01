<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AdminDelegatedAudienceExchangeTest extends TestCase
{
    use RefreshDatabase;

    private const BEARER = 'identity-admin-test-caller-credential';

    private const PERMISSION = 'app.admin.moderation.manage';

    private const AUDIENCES = ['school', 'commerce', 'files', 'ai', 'moderation', 'community'];

    public function test_school_staff_credentials_are_audience_bound_and_recheck_school_permissions(): void
    {
        $user = User::factory()->create();
        $school = (string) Str::uuid();
        $foreign = (string) Str::uuid();
        $role = 'director';
        $tenant = app(TenantContext::class);
        $this->mock(SchoolPermissionReader::class)->shouldReceive('roleFor')->andReturnUsing(
            static function (string $actor, string $permission) use ($user, $tenant, $school, &$role): ?string {
                return $actor === $user->id && $permission === self::PERMISSION && $tenant->key()->storedId() === $school ? $role : null;
            },
        );
        config()->set('identity.wire.credentials', [[
            'caller' => 'admin', 'sha256' => hash('sha256', self::BEARER),
            'operations' => ['identity.principals.exchange', 'identity.principals.validate'], 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
        $csrf = $this->get('/identity/csrf')->assertOk()->json('csrf_token');
        $this->withHeader('X-CSRF-TOKEN', $csrf)
            ->postJson('/identity/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->app->instance('identity.wire.session', ['id' => session()->getId(), 'account_id' => $user->id]);

        $credentials = [];
        foreach (self::AUDIENCES as $audience) {
            $issued = $this->call('exchange', ['audience' => $audience, 'school_id' => $school, 'permissions' => [self::PERMISSION]]);
            self::assertSame(200, $issued->status, json_encode($issued->body) ?: '');
            $credential = $this->result($issued)['actor_credential'];
            $credentials[$audience] = $credential;
            foreach (self::AUDIENCES as $recipient) {
                $validated = $this->call('validate', ['audience' => $recipient, 'school_id' => $school], $credential);
                self::assertSame($recipient === $audience ? 200 : 403, $validated->status);
                if ($recipient === $audience) {
                    self::assertSame('school_source', $this->result($validated)['credential_type']);
                    self::assertSame($user->id, $this->result($validated)['account_id']);
                }
            }
            self::assertSame(403, $this->call('validate', ['audience' => $audience, 'school_id' => $foreign], $credential)->status);
            $inferred = $this->call('validate', ['audience' => $audience], $credential);
            self::assertSame(200, $inferred->status);
            self::assertSame('school_source', $this->result($inferred)['credential_type']);
            self::assertSame($school, $this->result($inferred)['school_id']);
        }
        self::assertCount(count(self::AUDIENCES), array_unique($credentials));
        self::assertSame(422, $this->call('exchange', ['audience' => 'commerce', 'school_id' => $school])->status);
        self::assertSame(422, $this->call('exchange', ['audience' => 'commerce', 'school_id' => $school, 'permissions' => ['app.admin.*']])->status);
        self::assertSame(403, $this->call('exchange', ['audience' => 'government', 'school_id' => $school, 'permissions' => [self::PERMISSION]])->status);
        self::assertSame(403, $this->call('exchange', ['audience' => 'files', 'school_id' => $foreign, 'permissions' => [self::PERMISSION]])->status);
        $role = 'school-admin';
        self::assertSame(200, $this->call('validate', ['audience' => 'files', 'school_id' => $school], $credentials['files'])->status);
        $role = null;
        self::assertSame(403, $this->call('validate', ['audience' => 'files', 'school_id' => $school], $credentials['files'])->status);
        self::assertSame(403, $this->call('validate', ['audience' => 'files'], $credentials['files'])->status);
        self::assertSame(403, $this->call('exchange', ['audience' => 'files', 'school_id' => $school, 'permissions' => [self::PERMISSION]])->status);
    }

    private function call(string $action, array $payload, ?string $credential = null): WireResponse
    {
        $school = $action === 'exchange' ? ($payload['school_id'] ?? null) : null;
        $context = new CallContext(CallContext::uuid(), CallContext::uuid(),
            ['type' => $school === null ? 'platform' : 'school', 'owner' => 'identity', 'id' => $school, 'purpose' => 'principals.'.$action],
            actorCredential: $credential);

        return $this->app->make(WireKernel::class)->handle('POST', '/internal/v1/principals/'.$action,
            ['authorization' => 'Bearer '.self::BEARER], json_encode($context->envelope($payload, false), JSON_THROW_ON_ERROR));
    }

    private function result(WireResponse $response): array
    {
        return (array) ((array) $response->body['data'])['result'];
    }
}
