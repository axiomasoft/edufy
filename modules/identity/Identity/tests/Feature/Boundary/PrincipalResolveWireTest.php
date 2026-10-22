<?php

declare(strict_types=1);

namespace Identity\Tests\Feature\Boundary;

use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** identity.principal.resolve: batched status/canonical/flags/age facts; never birth_date or profile fields. */
final class PrincipalResolveWireTest extends TestCase
{
    use RefreshDatabase;
    use WireTestEnvelope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->allowCaller('school', ['identity.principal.resolve']);
    }

    public function test_resolves_every_status_without_leaking_birth_date(): void
    {
        $active = User::factory()->create(['name' => 'Hidden Name', 'birth_date' => '2014-05-17']);
        $alias = User::factory()->create();
        User::query()->whereKey($alias->id)->update(['merged_into_id' => $active->id, 'merged_at' => now()]);
        $blocked = User::factory()->create();
        User::query()->whereKey($blocked->id)->update(['blocked_at' => now()]);
        $erased = User::factory()->create();
        $erased->delete();
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $missing = (string) Str::uuid7();

        $response = $this->wire('identity.principal.resolve', ['account_ids' => [$active->id, $alias->id, $blocked->id, $erased->id, $admin->id, $missing]]);

        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('2014-05-17', $body);
        $this->assertStringNotContainsString('birth_date', $body);
        $this->assertStringNotContainsString('Hidden Name', $body);
        $accounts = collect($response->json('data.result.accounts'))->keyBy('account_id');

        $this->assertSame('active', $accounts[$active->id]['status']);
        $this->assertTrue($accounts[$active->id]['writable']);
        $this->assertSame($active->id, $accounts[$active->id]['canonical_id']);
        $history = [$active->id, $alias->id];
        sort($history);
        $this->assertSame($history, $accounts[$active->id]['history_ids']);
        $this->assertIsInt($accounts[$active->id]['age']['years']);
        $this->assertTrue($accounts[$active->id]['age']['minor']);

        $this->assertSame('merged', $accounts[$alias->id]['status']);
        $this->assertFalse($accounts[$alias->id]['writable']);
        $this->assertSame($active->id, $accounts[$alias->id]['canonical_id']);

        $this->assertSame('suspended', $accounts[$blocked->id]['status']);
        $this->assertFalse($accounts[$blocked->id]['writable'], 'F-4: a suspended account is never writable');
        $this->assertTrue($accounts[$blocked->id]['notifiable']);
        $this->assertSame('erased', $accounts[$erased->id]['status']);
        $this->assertFalse($accounts[$erased->id]['notifiable']);
        $this->assertFalse($accounts[$erased->id]['writable']);

        $this->assertTrue($accounts[$admin->id]['platform_administrator']);
        $this->assertFalse($accounts[$active->id]['platform_administrator']);

        $this->assertSame(['account_id' => $missing, 'exists' => false, 'canonical_id' => null, 'history_ids' => [], 'status' => 'missing',
            'writable' => false, 'platform_administrator' => false, 'notifiable' => false, 'age' => ['years' => null, 'band' => null, 'minor' => null]], $accounts[$missing]);
    }

    public function test_validates_the_batch(): void
    {
        $this->assertSame(422, $this->wire('identity.principal.resolve', ['account_ids' => []])->status());
        $this->assertSame(422, $this->wire('identity.principal.resolve', ['account_ids' => ['not-a-uuid']])->status());
        $tooMany = array_map(static fn (): string => (string) Str::uuid7(), range(1, 201));
        $this->assertSame(422, $this->wire('identity.principal.resolve', ['account_ids' => $tooMany])->status());
    }

    public function test_rejects_a_caller_without_the_operation(): void
    {
        $this->allowCaller('school', ['identity.guardianship.read']);

        $this->assertSame(403, $this->wire('identity.principal.resolve', ['account_ids' => [(string) Str::uuid7()]])->status());
    }

    public function test_rejects_a_foreign_scope_owner(): void
    {
        $response = $this->withToken($this->secret)->postJson('/internal/v1/principal/resolve', [
            'operation_id' => (string) Str::uuid7(), 'correlation_id' => (string) Str::uuid7(), 'causation_id' => null, 'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'school', 'id' => null, 'purpose' => 'principal.resolve'], 'reason' => null,
            'payload' => ['account_ids' => [(string) Str::uuid7()]],
        ]);

        $this->assertContains($response->status(), [403, 422]);
    }
}
