<?php

declare(strict_types=1);

namespace Identity\Tests\Feature;

use Edufy\Wire\Server\WireKernel;
use Identity\Domain\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** C2.1: identity.account_reader.* and platform_administrator_directory served by the owner (ids and booleans only). */
final class AccountReaderWireTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'identity-account-reader-secret-value-32';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grant([
            'identity.account_reader.exists',
            'identity.account_reader.is_platform_administrator',
            'identity.account_reader.notification_recipient_ids',
            'identity.platform_administrator_directory.administrator_ids',
        ]);
    }

    public function test_answers_account_facts_without_profile_fields(): void
    {
        $user = User::factory()->create(['name' => 'Hidden Person']);
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $unknown = (string) Str::uuid7();

        $exists = $this->wire('account-reader/exists', 'account_reader.exists', ['user_id' => $user->id]);
        $this->assertSame(200, $exists->status(), (string) $exists->getContent());
        $this->assertTrue($exists->json('data.result'));
        $this->assertStringNotContainsString('Hidden Person', (string) $exists->getContent());
        $this->assertFalse($this->wire('account-reader/exists', 'account_reader.exists', ['user_id' => $unknown])->json('data.result'));
        $this->assertFalse($this->wire('account-reader/exists', 'account_reader.exists', ['user_id' => 'not-a-uuid'])->json('data.result'));

        $this->assertTrue($this->wire('account-reader/is-platform-administrator', 'account_reader.is_platform_administrator', ['user_id' => $admin->id])->json('data.result'));
        $this->assertFalse($this->wire('account-reader/is-platform-administrator', 'account_reader.is_platform_administrator', ['user_id' => $user->id])->json('data.result'));

        $recipients = $this->wire('account-reader/notification-recipient-ids', 'account_reader.notification_recipient_ids', ['user_ids' => [$user->id, $unknown, 'bad']])->json('data.result');
        $this->assertSame([$user->id], $recipients);

        $this->assertContains($admin->id, $this->wire('platform-administrator-directory/administrator-ids', 'platform_administrator_directory.administrator_ids', [])->json('data.result'));
    }

    public function test_rejects_a_caller_without_the_operation(): void
    {
        $this->grant(['identity.account_reader.exists']);

        $this->assertSame(403, $this->wire('account-reader/is-platform-administrator', 'account_reader.is_platform_administrator', ['user_id' => (string) Str::uuid7()])->status());
    }

    /** @param list<string> $operations */
    private function grant(array $operations): void
    {
        config()->set('identity.wire.credentials', [[
            'caller' => 'government', 'sha256' => hash('sha256', $this->secret), 'operations' => $operations, 'testing' => true,
        ]]);
        $this->app->forgetInstance(WireKernel::class);
    }

    /** @param array<string, mixed> $payload */
    private function wire(string $path, string $operation, array $payload): TestResponse
    {
        return $this->withToken($this->secret)->postJson('/internal/v1/'.$path, [
            'operation_id' => (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => 'platform', 'owner' => 'identity', 'id' => null, 'purpose' => $operation],
            'reason' => null,
            'payload' => (object) $payload,
        ]);
    }
}
