<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Wire\Server\WireKernel;
use Identity\Application\Principals\ExchangeActorCredential;
use Identity\Application\Sessions\IdentitySessionGate;
use Identity\Contracts\SchoolPermissionReader;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class AsyncRunDelegationAndAiEventsAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_events_delegation_is_scoped_rotatable_and_revocable_without_retaining_secrets(): void
    {
        $actor = User::factory()->create();
        $school = (string) Str::uuid7();
        $run = (string) Str::uuid7();
        $permission = 'app.vaulter.ai.use';
        $this->mock(SchoolPermissionReader::class)->shouldReceive('roleFor')->with($actor->id, $permission)->andReturn('director');
        $session = app(IdentitySessionGate::class)->open($actor, (string) Str::uuid7(), 5);
        $source = app(ExchangeActorCredential::class)->execute($session, 'school', $school, [$permission]);
        $files = 'files-test-delegation-internal-credential';
        $ai = 'aicore-test-delegation-internal-credential';
        config(['identity.wire.credentials' => [
            ['caller' => 'files', 'sha256' => hash('sha256', $files), 'testing' => true,
                'operations' => ['identity.principals.delegate_async_run', 'identity.principals.revoke_delegation']],
            ['caller' => 'ai', 'sha256' => hash('sha256', $ai), 'testing' => true,
                'operations' => ['identity.principals.validate_run_delegation', 'identity.principals.validate']],
        ]]);
        app()->forgetInstance(WireKernel::class);
        $wire = static function ($path, $scope, $token, $credential, $payload) use ($school) {
            return app(WireKernel::class)->handle('POST', '/internal/v1/principals/'.$path, ['authorization' => 'Bearer '.$token], json_encode([
                'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'reason' => null,
                'actor_credential' => $credential, 'causation_id' => null,
                'scope' => ['type' => $scope, 'owner' => 'identity', 'id' => $scope === 'school' ? $school : null, 'purpose' => 'principals.'.str_replace('-', '_', $path)],
                'payload' => $payload,
            ], JSON_THROW_ON_ERROR));
        };
        $grant = static fn () => $wire('delegate-async-run', 'school', $files, $source['actor_credential'], [
            'audience' => 'ai', 'run_id' => $run, 'school_id' => $school, 'permissions' => [$permission],
            'operations' => ['ai.runs.events.read'], 'ttl_seconds' => 900,
        ]);
        $issued = $grant();
        self::assertSame(200, $issued->status, $issued->json());
        $first = $issued->body['data']->result['actor_credential'];
        $issued = $grant();
        self::assertSame(200, $issued->status);
        $token = $issued->body['data']->result;
        self::assertNotSame($first, $token['actor_credential']);
        self::assertLessThanOrEqual($session->expires_at->getTimestamp(), strtotime($token['expires_at']));
        self::assertDatabaseHas('idt_actor_credentials', ['credential_hash' => hash('sha256', $token['actor_credential'])]);
        self::assertSame(0, DB::table('idt_wire_commands')->count());
        $validate = static fn ($secret, $id) => $wire('validate-run-delegation', 'platform', $ai, $secret, [
            'audience' => 'ai', 'run_id' => $id, 'school_id' => $school, 'operation' => 'ai.runs.events.read',
        ]);
        self::assertSame(403, $validate($first, $run)->status);
        self::assertSame(403, $validate($token['actor_credential'], (string) Str::uuid7())->status);
        self::assertSame(200, $validate($token['actor_credential'], $run)->status);
        $revoke = $wire('revoke-delegation', 'school', $files, null, ['delegation_id' => $token['delegation_id'], 'run_id' => $run]);
        self::assertSame(200, $revoke->status, $revoke->json());
        self::assertSame(403, $validate($token['actor_credential'], $run)->status);
        $new = $grant()->body['data']->result;
        $session->forceFill(['revoked_at' => now()])->save();
        self::assertSame(403, $validate($new['actor_credential'], $run)->status);
    }
}
