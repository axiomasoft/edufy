<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Closure;
use Edufy\Wire\Server\WireKernel;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ContactResolveTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-contacts-secret-value-32';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('identity.wire.credentials', [[
            'caller' => 'notifications',
            'sha256' => hash('sha256', $this->secret),
            'operations' => ['identity.contacts.resolve'],
            'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    public function test_resolves_active_merged_missing_revoked_and_deleted_without_writing_or_profile_fields(): void
    {
        $active = User::factory()->create([
            'name' => 'Hidden Name',
            'phone' => '+79990000991',
            'avatar_url' => 'https://cdn.example/hidden.png',
        ]);
        $active->forceFill(['principal_revision' => 3])->save();

        $survivor = User::factory()->create();
        $survivor->forceFill(['principal_revision' => 6])->save();
        $alias = User::factory()->create(['name' => 'Alias Name', 'email' => 'alias-hidden@example.test']);
        $alias->forceFill(['merged_into_id' => $survivor->id, 'merged_at' => now(), 'principal_revision' => 2])->save();

        $blockedAlias = User::factory()->create();
        $blockedAlias->forceFill([
            'merged_into_id' => $survivor->id,
            'merged_at' => now(),
            'blocked_at' => now(),
            'principal_revision' => 9,
        ])->save();

        $retired = User::factory()->create();
        $retired->forceFill(['merged_into_id' => $survivor->id, 'merged_at' => now()])->save();
        $retired->delete();

        $blocked = User::factory()->create();
        $blocked->forceFill(['blocked_at' => now(), 'principal_revision' => 4])->save();

        $blockedAndDeleted = User::factory()->create();
        $blockedAndDeleted->forceFill(['blocked_at' => now()])->save();
        $blockedAndDeleted->delete();

        $deleted = User::factory()->create();
        $deleted->delete();

        $doomed = User::factory()->create();
        $doomed->forceFill(['principal_revision' => 8])->save();
        $orphan = User::factory()->create();
        $orphan->forceFill(['merged_into_id' => $doomed->id, 'merged_at' => now()])->save();
        $doomed->delete();

        $unknown = (string) Str::uuid7();
        $requested = [
            $active->id,
            $alias->id,
            $unknown,
            $blocked->id,
            $deleted->id,
            $blockedAlias->id,
            $retired->id,
            $orphan->id,
            $blockedAndDeleted->id,
            $active->id,
        ];

        $before = $this->userSnapshot();
        $response = $this->resolve($requested);
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertSame($before, $this->userSnapshot());

        $body = (string) $response->getContent();
        foreach ([$active->email, $active->name, $active->phone, $active->avatar_url, $alias->email, $alias->name, 'password'] as $secret) {
            $this->assertIsString($secret);
            $this->assertStringNotContainsString($secret, $body);
        }

        $result = $response->json('data.result');
        $this->assertSame([
            [
                'account_id' => $active->id,
                'canonical_account_id' => $active->id,
                'channel' => 'in_app',
                'disposition' => 'active',
                'revision' => 3,
            ],
            [
                'account_id' => $alias->id,
                'canonical_account_id' => $survivor->id,
                'channel' => 'in_app',
                'disposition' => 'merged',
                'revision' => 6,
            ],
            [
                'account_id' => $blockedAlias->id,
                'canonical_account_id' => $survivor->id,
                'channel' => 'in_app',
                'disposition' => 'merged',
                'revision' => 6,
            ],
            [
                'account_id' => $retired->id,
                'canonical_account_id' => $survivor->id,
                'channel' => 'in_app',
                'disposition' => 'merged',
                'revision' => 6,
            ],
        ], $result['contacts']);
        $this->assertSame([
            ['account_id' => $unknown, 'disposition' => 'missing'],
            ['account_id' => $blocked->id, 'disposition' => 'revoked'],
            ['account_id' => $deleted->id, 'disposition' => 'missing'],
            ['account_id' => $orphan->id, 'disposition' => 'missing'],
            ['account_id' => $blockedAndDeleted->id, 'disposition' => 'missing'],
        ], $result['refusals']);
        $this->assertSame('done', $response->json('status'));
        $this->assertNull($response->json('revision'));

        $empty = $this->resolve([]);
        $this->assertSame(200, $empty->status(), (string) $empty->getContent());
        $this->assertSame(['contacts' => [], 'refusals' => []], $empty->json('data.result'));
        $this->assertSame($before, $this->userSnapshot());
    }

    public function test_cycles_and_chains_longer_than_eight_are_missing(): void
    {
        $within = $this->chain(hops: 8);
        $beyond = $this->chain(hops: 9);
        $left = User::factory()->create();
        $right = User::factory()->create();
        $this->withoutMergeTrigger(function () use ($left, $right): void {
            $left->forceFill(['merged_into_id' => $right->id, 'merged_at' => now()])->save();
            $right->forceFill(['merged_into_id' => $left->id, 'merged_at' => now()])->save();
        });
        $canonical = $within[8];
        $canonical->forceFill(['principal_revision' => 11])->save();

        $before = $this->userSnapshot();
        $response = $this->resolve([$within[0]->id, $beyond[0]->id, $left->id, $right->id]);
        $this->assertSame(200, $response->status(), (string) $response->getContent());
        $this->assertSame($before, $this->userSnapshot());
        $this->assertSame([
            [
                'account_id' => $within[0]->id,
                'canonical_account_id' => $canonical->id,
                'channel' => 'in_app',
                'disposition' => 'merged',
                'revision' => 11,
            ],
        ], $response->json('data.result.contacts'));
        $this->assertSame([
            ['account_id' => $beyond[0]->id, 'disposition' => 'missing'],
            ['account_id' => $left->id, 'disposition' => 'missing'],
            ['account_id' => $right->id, 'disposition' => 'missing'],
        ], $response->json('data.result.refusals'));
    }

    /** @param list<string> $accountIds */
    private function resolve(array $accountIds): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/contacts/resolve', [
            'operation_id' => (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => [
                'type' => 'school',
                'owner' => 'identity',
                'id' => (string) Str::uuid7(),
                'purpose' => 'contacts.resolve',
            ],
            'reason' => null,
            'payload' => ['account_ids' => $accountIds, 'purpose' => 'in_app_delivery'],
        ]);
    }

    /** @return list<User> */
    private function chain(int $hops): array
    {
        $users = [];
        for ($i = 0; $i <= $hops; $i++) {
            $users[] = User::factory()->create();
        }
        $this->withoutMergeTrigger(function () use ($users, $hops): void {
            for ($i = 0; $i < $hops; $i++) {
                $users[$i]->forceFill([
                    'merged_into_id' => $users[$i + 1]->id,
                    'merged_at' => now(),
                ])->save();
            }
        });

        return $users;
    }

    private function withoutMergeTrigger(Closure $callback): void
    {
        DB::statement('ALTER TABLE users DISABLE TRIGGER idt_merge_shape');
        try {
            $callback();
        } finally {
            DB::statement('ALTER TABLE users ENABLE TRIGGER idt_merge_shape');
        }
    }

    /** @return list<array<string, mixed>> */
    private function userSnapshot(): array
    {
        return DB::table('users')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    }
}
