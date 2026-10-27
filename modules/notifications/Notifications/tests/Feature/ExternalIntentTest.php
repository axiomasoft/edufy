<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\CredentialStore;
use Edufy\Wire\Server\HandlerRegistry;
use Edufy\Wire\Server\IdempotencyRegistry;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Notifications\Application\Categories\EmitterOwnership;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;
use Notifications\Application\Delivery\ExternalDeliveryProvider;
use Notifications\Application\Delivery\ExternalIntentMachine;
use Notifications\Application\Ports\Identity\ContactDirectory;
use Notifications\Contracts\NotificationCategory;
use Notifications\Contracts\NotificationChannel;
use Notifications\Domain\Models\NotificationCategoryRecord;
use Notifications\Domain\Models\NotificationDeliveryIntent;
use Notifications\Domain\Models\NotificationExternalAuthorization;
use Notifications\Domain\Models\NotificationExternalIntent;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Categories\CategoryCatalog;
use Notifications\Presentation\Internal\IntentHandlers;
use Tests\TestCase;

final class ExternalIntentTest extends TestCase
{
    private const BEARER = 'notifications-intent-bearer-secret';

    private ScriptedExternalDelivery $provider;

    private ScriptedContactDirectory $contacts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh')->assertSuccessful();
        OwnerRuntimeFixture::connect();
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

    protected function tearDown(): void
    {
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_mandatory_crisis_delivers_immediately_with_disabled_preferences_and_daily_digest_policy(): void
    {
        $this->assertMandatoryCrisisDelivery(enforceOwnership: false);
    }

    public function test_owner_declared_school_crisis_preserves_new_delivery_and_replay_with_the_prepared_guard(): void
    {
        $this->assertMandatoryCrisisDelivery(enforceOwnership: true);
    }

    private function assertMandatoryCrisisDelivery(bool $enforceOwnership): void
    {
        app(SynchronizeCategoryCatalog::class)->synchronize();
        $this->assertSame('aicore', NotificationCategoryRecord::query()->where('key', 'crisis')->sole()->owner_module);
        if ($enforceOwnership) {
            // Explicit test wiring proves compatibility without changing the live handler registration.
            $catalog = app(ContractCatalog::class);
            $handlers = new HandlerRegistry($catalog, 'notifications');
            $handlers->bind('notifications.intents.submit', static function ($request) {
                app(EmitterOwnership::class)->assertIntent($request);

                return app(IntentHandlers::class)->submit($request);
            }, static fn ($request): string => 'service:'.$request->caller->service);
            $handlers->bind('notifications.intents.status', static fn ($request) => app(IntentHandlers::class)->status($request));
            $this->app->instance(WireKernel::class, new WireKernel(
                catalog: $catalog, owner: 'notifications',
                credentials: new CredentialStore('notifications', config('notifications.wire.credentials'), false),
                handlers: $handlers, registry: app(IdempotencyRegistry::class),
            ));
        } else {
            $this->app->bind(EmitterOwnership::class, static fn () => throw new \LogicException('Ownership cutover is not active.'));
            $this->app->bind(CategoryCatalog::class, static fn () => throw new \LogicException('Admission and delivery must not load catalogs.'));
        }
        foreach ([NotificationChannel::Push, NotificationChannel::Email, NotificationChannel::Sms] as $channel) {
            NotificationPreference::query()->create([
                'user_id' => $this->recipient(), 'category' => NotificationCategory::Crisis,
                'channel' => $channel, 'is_enabled' => false,
            ]);
        }
        DB::table('carrier_policy_override')->insert([
            'scope_type' => 'user', 'scope_id' => $this->recipient(), 'setting_key' => 'notifications.digest_mode',
            'value' => json_encode('daily_digest'), 'updated_at' => now(),
        ]);
        $this->contacts->active($this->recipient());
        $body = $this->envelope([
            'category' => 'crisis', 'audience_ref' => 'auth-ref', 'visibility_revision' => 1,
            'purpose' => 'crisis.detected', 'purpose_version' => 1, 'recipient_ids' => [$this->recipient()],
            'delivery_key' => 'mandatory-digest-disabled',
        ], 'intents.submit');
        // This must exercise a NEW school/crisis request, not a grandfathered stored intent.
        $this->assertSame(0, NotificationExternalIntent::query()->count());
        $submitted = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $body);
        $submitted->assertStatus(202);
        $id = $submitted->json('data.result.intent_id');
        $row = NotificationExternalIntent::query()->sole();
        $this->assertSame('school', $row->caller_service);
        $this->assertSame('crisis', $row->category);
        $this->assertSame('pending', $row->state);
        $this->assertSame('pending', $this->state($id));

        $replay = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $body);
        $replay->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
        $this->assertEquals($submitted->json(), $replay->json());
        $this->assertSame(1, NotificationExternalIntent::query()->count());
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame('confirmed', $this->state($id));

        $afterDelivery = $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $body);
        $afterDelivery->assertStatus(202)->assertHeader('Edufy-Idempotent-Replay', 'true');
        $this->assertEquals($submitted->json(), $afterDelivery->json());
        $this->assertSame(0, app(ExternalIntentMachine::class)->relay());
        $this->assertSame(1, $this->provider->submits);
        $this->assertSame(1, NotificationExternalIntent::query()->count());
        $this->assertSame([$this->recipient()], $this->provider->recipients);
        $this->assertSame(3, NotificationPreference::query()->where('is_enabled', false)->count());
        $this->assertSame(0, app(TenantContext::class)->runFor(TenantKey::platform(),
            fn (): int => NotificationDeliveryIntent::query()->where('kind', 'digest')->count()));
    }

    public function test_new_school_crisis_requires_a_valid_bearer_and_explicit_submit_permission(): void
    {
        $statusBearer = 'notifications-status-only-bearer-secret';
        config()->set('notifications.wire.credentials', [[
            'caller' => 'school', 'sha256' => hash('sha256', $statusBearer),
            'operations' => ['notifications.intents.status'], 'testing' => true,
        ]]);
        $body = $this->envelope([
            'category' => 'crisis', 'audience_ref' => 'auth-ref', 'visibility_revision' => 1,
            'purpose' => 'crisis.detected', 'purpose_version' => 1, 'recipient_ids' => [$this->recipient()],
            'delivery_key' => 'unauthorized-crisis',
        ], 'intents.submit');
        $this->withHeader('Authorization', '')->postJson('/internal/v1/intents/submit', $body)->assertStatus(401);
        $this->withToken('unregistered-notifications-bearer-secret')->postJson('/internal/v1/intents/submit', $body)->assertStatus(401);
        $this->withToken($statusBearer)->postJson('/internal/v1/intents/submit', $body)->assertStatus(403);
        $this->assertSame(0, NotificationExternalIntent::query()->count());
        $this->assertSame(0, NotificationExternalAuthorization::query()->count());
        $this->assertSame(0, $this->provider->submits);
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
        $row->recipient_results = [$recipient => ['state' => 'submitting', 'key' => $key]];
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

    public function test_all_recipients_are_delivered_and_replay_does_not_send_again(): void
    {
        $ids = [$this->recipient(), (string) Str::uuid7()];
        $this->contacts->answer = ['contacts' => array_map(static fn (string $id): array => [
            'account_id' => $id, 'canonical_account_id' => $id, 'channel' => 'in_app', 'disposition' => 'active', 'revision' => 1,
        ], $ids), 'refusals' => []];
        $submitted = $this->submit(deliveryKey: 'all', recipients: $ids);
        $this->assertSame(202, $submitted->status());
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame($ids, $this->provider->recipients);
        $this->assertSame('confirmed', $this->state((string) $submitted->json('data.result.intent_id')));
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame(2, $this->provider->submits);
    }

    public function test_rejected_first_recipient_does_not_lose_the_second_mandatory_crisis_delivery(): void
    {
        $ids = [$this->recipient(), (string) Str::uuid7()];
        $this->contacts->answer = ['contacts' => array_map(static fn (string $id): array => [
            'account_id' => $id, 'canonical_account_id' => $id, 'channel' => 'in_app', 'disposition' => 'active', 'revision' => 1,
        ], $ids), 'refusals' => []];
        $this->provider->submitResults = ['rejected', 'accepted'];
        $submitted = $this->submit(deliveryKey: 'crisis-partial', category: 'crisis', recipients: $ids);
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame($ids, $this->provider->recipients);
        $row = NotificationExternalIntent::findOrFail($submitted->json('data.result.intent_id'));
        $this->assertSame('failed', $row->state);
        $this->assertSame(['failed', 'confirmed'], array_column($row->recipient_results, 'state'));
    }

    public function test_owner_revoke_accepted_during_contact_resolution_prevents_the_effect(): void
    {
        $this->contacts->active($this->recipient());
        $submitted = $this->submit(deliveryKey: 'inflight-revoke', sensitive: true);
        $this->contacts->callback = function (): void {
            $this->assertSame(0, DB::connection()->transactionLevel());
            $response = $this->submit(deliveryKey: 'inflight-revoke-deny', sensitive: true, allowed: false);
            $this->assertSame(202, $response->status());
        };
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame(0, $this->provider->submits);
        $this->assertSame('failed', $this->state((string) $submitted->json('data.result.intent_id')));
    }

    public function test_merged_alias_and_canonical_recipient_share_one_provider_effect(): void
    {
        $alias = $this->recipient();
        $canonical = (string) Str::uuid7();
        $this->contacts->answer = ['contacts' => [
            ['account_id' => $alias, 'canonical_account_id' => $canonical, 'channel' => 'in_app', 'disposition' => 'merged', 'revision' => 2],
            ['account_id' => $canonical, 'canonical_account_id' => $canonical, 'channel' => 'in_app', 'disposition' => 'active', 'revision' => 2],
        ], 'refusals' => []];
        $submitted = $this->submit(deliveryKey: 'dedup-merge', recipients: [$alias, $canonical]);
        app(ExternalIntentMachine::class)->relay();
        $this->assertSame([$canonical], $this->provider->recipients);
        $this->assertSame('confirmed', $this->state((string) $submitted->json('data.result.intent_id')));
        $this->assertSame(0, NotificationExternalIntent::query()->where('successor_of', $submitted->json('data.result.intent_id'))->count());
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
        ?array $recipients = null,
    ): TestResponse {
        return $this->withToken(self::BEARER)->postJson('/internal/v1/intents/submit', $this->envelope([
            'category' => $category,
            'audience_ref' => 'auth-ref',
            'visibility_revision' => 1,
            'purpose' => $purpose,
            'purpose_version' => 1,
            'recipient_ids' => $allowed ? ($recipients ?? [$recipient ?? $this->recipient()]) : [],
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

    public array $recipients = [];

    /** @var list<string> */
    public array $submitResults = [];

    /** @var list<string> */
    public array $statusResults = [];

    public function submit(string $idempotencyKey, string $canonicalAccountId): string
    {
        $this->submits++;
        $this->recipients[] = $canonicalAccountId;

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

    public ?\Closure $callback = null;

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
        if ($this->callback !== null) {
            $callback = $this->callback;
            $this->callback = null;
            $callback();
        }

        return $this->answer;
    }
}

final class CrisisAiHint {}
