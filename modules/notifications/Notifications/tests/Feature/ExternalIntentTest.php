<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\ExternalIntentMachine;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Domain\Models\NotificationExternalIntent;
use Tests\TestCase;

final class ExternalIntentTest extends TestCase
{
    use RefreshDatabase;

    private const BEARER = 'notifications-intent-bearer-secret';

    private ScriptedExternalDelivery $provider;

    private ScriptedContactDirectory $contacts;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('notifications.wire.credentials', [[
            'caller' => 'school',
            'sha256' => hash('sha256', self::BEARER),
            'operations' => ['notifications.intents.submit', 'notifications.intents.status'],
            'testing' => true,
        ]]);
        $this->provider = new ScriptedExternalDelivery;
        $this->contacts = new ScriptedContactDirectory;
        $this->app->instance(ExternalDeliveryProvider::class, $this->provider);
        $this->app->instance(ContactDirectory::class, $this->contacts);
        $this->app->forgetInstance(WireKernel::class);
        $this->app->forgetInstance(CredentialStore::class);
        $this->app->forgetInstance(ExternalIntentMachine::class);
    }

    public function test_replay_returns_the_stored_intent_and_a_different_input_conflicts(): void
    {
        $operation = (string) Str::uuid7();
        $body = $this->envelope([
            'category' => 'grades',
            'audience_ref' => 'auth-ref',
            'visibility_revision' => 1,
            'purpose' => 'mark.published',
            'purpose_version' => 1,
            'recipient_ids' => [$this->recipient()],
            'delivery_key' => 'delivery-replay',
            'sensitive' => false,
            'authorization_allowed' => true,
        ], 'intents.submit', $operation);
        $first = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $body);
        $again = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $body);
        $this->assertSame(202, $first->status(), (string) $first->getContent());
        $this->assertSame($first->json('data.result.intent_id'), $again->json('data.result.intent_id'));
        $this->assertSame('true', $again->headers->get('Edufy-Idempotent-Replay'));
        $this->assertSame(1, NotificationExternalIntent::query()->count());

        $conflict = $body;
        $conflict['payload']['delivery_key'] = 'delivery-other';
        $rejected = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $conflict);
        $this->assertSame(409, $rejected->status());
        $this->assertSame('idempotency_conflict', $rejected->json('code'));

        $sameKey = $body;
        $sameKey['operation_id'] = (string) Str::uuid7();
        $repeated = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $sameKey);
        $this->assertSame(202, $repeated->status(), (string) $repeated->getContent());
        $this->assertSame($first->json('data.result.intent_id'), $repeated->json('data.result.intent_id'));

        $changed = $sameKey;
        $changed['operation_id'] = (string) Str::uuid7();
        $changed['payload']['purpose'] = 'other.purpose';
        $different = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $changed);
        $this->assertSame(409, $different->status());
        $this->assertSame('idempotency_conflict', $different->json('code'));
    }

    public function test_sensitive_revoke_before_relay_does_not_call_the_provider(): void
    {
        $this->contacts->active($this->recipient());
        $this->provider->submitResults = ['accepted'];
        $submitted = $this->submit(deliveryKey: 'delivery-revoke', sensitive: true);
        $this->assertSame(202, $submitted->status(), (string) $submitted->getContent());
        $revoked = $this->submit(deliveryKey: 'delivery-revoke-auth', sensitive: true, allowed: false);
        $this->assertSame(202, $revoked->status(), (string) $revoked->getContent());

        $this->assertSame(0, app(ExternalIntentMachine::class)->relay());
        $this->assertSame(0, $this->provider->submits);
        $this->assertSame('failed', $this->state((string) $submitted->json('data.result.intent_id')));
    }

    public function test_merged_recipient_creates_a_successor_and_does_not_send(): void
    {
        $recipient = $this->recipient();
        $canonical = (string) Str::uuid7();
        $this->contacts->answer = ['contacts' => [[
            'account_id' => $recipient,
            'canonical_account_id' => $canonical,
            'channel' => 'in_app',
            'disposition' => 'merged',
            'revision' => 4,
        ]], 'refusals' => []];
        $this->provider->submitResults = ['accepted'];
        $submitted = $this->submit(deliveryKey: 'delivery-merge', recipient: $recipient);
        $this->assertSame(202, $submitted->status(), (string) $submitted->getContent());

        app(ExternalIntentMachine::class)->relay();
        $this->assertSame(0, $this->provider->submits);
        $original = (string) $submitted->json('data.result.intent_id');
        $this->assertSame('failed', $this->state($original));
        $successor = NotificationExternalIntent::query()->where('successor_of', $original)->first();
        $this->assertNotNull($successor);
        $this->assertSame('pending', $successor->state);
        $this->assertSame([$canonical], $successor->recipient_ids);
    }

    public function test_timeout_after_accept_is_not_submitted_again(): void
    {
        $this->contacts->active($this->recipient());
        $this->provider->submitResults = ['timeout_after_accept'];
        $submitted = $this->submit(deliveryKey: 'delivery-timeout');
        $this->assertSame(202, $submitted->status(), (string) $submitted->getContent());
        $machine = app(ExternalIntentMachine::class);
        $machine->relay();
        $this->assertSame('uncertain', $this->state((string) $submitted->json('data.result.intent_id')));
        $machine->relay();
        $this->assertSame(1, $this->provider->submits);
        $this->assertSame('uncertain', $this->state((string) $submitted->json('data.result.intent_id')));
    }

    public function test_restart_reconciles_a_submitting_row_without_a_second_submit(): void
    {
        $recipient = $this->recipient();
        $key = (string) Str::uuid7();
        $row = NotificationExternalIntent::query()->create([
            'caller_service' => 'school',
            'operation_id' => (string) Str::uuid7(),
            'input_hash' => str_repeat('a', 64),
            'delivery_key' => 'delivery-restart',
            'category' => 'grades',
            'authorization_ref' => 'auth-ref',
            'visibility_revision' => 1,
            'purpose' => 'mark.published',
            'purpose_version' => 1,
            'recipient_ids' => [$recipient],
            'sensitive' => false,
            'state' => 'submitting',
            'provider_key' => $key,
        ]);
        $this->provider->statusResults = ['absent'];
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame(0, $this->provider->submits);
        $this->assertSame(1, $this->provider->statuses);
        $row->refresh();
        $this->assertSame('pending', $row->state);
        $this->assertSame($key, $row->provider_key);

        $row->state = 'submitting';
        $row->save();
        $this->provider->statusResults = ['unknown'];
        app(ExternalIntentMachine::class)->relay();
        $row->refresh();
        $this->assertSame('operator_needed', $row->state);
        $this->assertSame(0, $this->provider->submits);
    }

    public function test_crisis_intent_delivers_while_an_ai_port_would_throw(): void
    {
        $called = false;
        $this->app->bind(CrisisAiHint::class, function () use (&$called): never {
            $called = true;
            throw new CapabilityUnavailable('notifications.ai.crisis', 'ai', 'down');
        });
        $this->contacts->active($this->recipient());
        $this->provider->submitResults = ['accepted'];
        $submitted = $this->submit(deliveryKey: 'delivery-crisis', category: 'crisis');
        $this->assertSame(202, $submitted->status(), (string) $submitted->getContent());
        app(ExternalIntentMachine::class)->relay();
        $this->assertFalse($called);
        $this->assertSame(1, $this->provider->submits);
        $this->assertSame('confirmed', $this->state((string) $submitted->json('data.result.intent_id')));
    }

    private function state(string $id): string
    {
        $status = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/status', $this->envelope([
            'intent_id' => $id,
        ], 'intents.status'));
        $this->assertSame(200, $status->status(), (string) $status->getContent());

        return (string) $status->json('data.result.state');
    }

    private function submit(
        ?string $operation = null,
        string $deliveryKey = 'delivery-1',
        string $purpose = 'mark.published',
        bool $sensitive = false,
        bool $allowed = true,
        ?string $recipient = null,
        string $category = 'grades',
    ): TestResponse {
        return $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $this->envelope([
            'category' => $category,
            'audience_ref' => 'auth-ref',
            'visibility_revision' => 1,
            'purpose' => $purpose,
            'purpose_version' => 1,
            'recipient_ids' => $allowed ? [$recipient ?? $this->recipient()] : [],
            'delivery_key' => $deliveryKey,
            'sensitive' => $sensitive,
            'authorization_allowed' => $allowed,
        ], 'intents.submit', $operation));
    }

    /** @param array<string, mixed> $payload */
    private function envelope(array $payload, string $purpose, ?string $operation = null): array
    {
        return [
            'operation_id' => $operation ?? (string) Str::uuid7(),
            'correlation_id' => (string) Str::uuid7(),
            'causation_id' => null,
            'actor_credential' => null,
            'scope' => ['type' => 'school', 'owner' => 'notifications', 'id' => (string) Str::uuid7(), 'purpose' => $purpose],
            'reason' => null,
            'payload' => $payload,
            'expected_revision' => null,
        ];
    }

    private function recipient(): string
    {
        return '01920000-0000-7000-8000-0000000000b1';
    }
}

final class ScriptedExternalDelivery implements ExternalDeliveryProvider
{
    public int $submits = 0;

    public int $statuses = 0;

    /** @var list<string> */
    public array $submitResults = [];

    /** @var list<string> */
    public array $statusResults = [];

    public function submit(string $idempotencyKey, string $canonicalAccountId): string
    {
        $this->submits++;

        return array_shift($this->submitResults) ?? 'accepted';
    }

    public function status(string $idempotencyKey): string
    {
        $this->statuses++;

        return array_shift($this->statusResults) ?? 'unknown';
    }
}

final class ScriptedContactDirectory implements ContactDirectory
{
    /** @var array{contacts: list<array<string, mixed>>, refusals: list<array<string, mixed>>} */
    public array $answer = ['contacts' => [], 'refusals' => []];

    public function active(string $accountId): void
    {
        $this->answer = ['contacts' => [[
            'account_id' => $accountId,
            'canonical_account_id' => $accountId,
            'channel' => 'in_app',
            'disposition' => 'active',
            'revision' => 1,
        ]], 'refusals' => []];
    }

    public function resolve(array $accountIds, string $purpose): array
    {
        return $this->answer;
    }
}

final class CrisisAiHint {}
