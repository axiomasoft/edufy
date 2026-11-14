<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature\Boundary;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageView;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Support\Data\Page;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;
use Messenger\Infrastructure\Chatom\MessengerChatomPlugin;
use Messenger\Infrastructure\Chatom\ReleaseHeldCommand;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

/** Actual Moderation/Identity HTTP, native Community writers and runtime LOGINs on PG16.
 * Local capabilities, conversation policy, Files grants and human completion are explicit fixtures. */
final class CurrentPrescreenVerdictTest extends ServiceTestCase
{
    use CommittedDatabase;

    private OwnerApplications $owners;

    private array $account;

    private string $peer;

    private HttpPrescreenGate $gate;

    private WireClient $client;

    private string $moderation;

    private string $secret;

    private string $school;

    private array $history = [];

    private array $saved = [];

    private ?string $base = null;

    protected function setUp(): void
    {
        $this->env('MESSENGER_CHATOM_ENABLED', 'true');
        parent::setUp();
        OwnerRuntimeFixture::connect();
        self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);
        self::assertFalse(class_exists('Moderation\\Domain\\Models\\PrescreenVerdict'));
        $this->owners = new OwnerApplications;
        $identity = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/community-authorization.php', ['action' => 'seed']);
        self::assertSame('identity_runtime', $identity['login']);
        $this->account = $identity['teacher'];
        $this->peer = $identity['outsider']['id'];
        $this->school = (string) Str::uuid7();
        $seed = $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/manual-crisis.php',
            ['school' => $this->school, 'staff' => [['id' => $this->account['id'], 'position' => 'teacher', 'active' => true]]]);
        self::assertSame($this->school, $seed['school']);
        $schoolSecret = bin2hex(random_bytes(24));
        $schoolUrl = $this->owners->serve('school', [$this->grant($schoolSecret, ['school.actor_context.resolve'])]);
        $this->env('COMMUNITY_SCHOOL_URL', $schoolUrl);
        $this->env('COMMUNITY_SCHOOL_CREDENTIAL', $schoolSecret);
        $identitySecret = bin2hex(random_bytes(24));
        $identityUrl = $this->owners->serve('identity', [$this->grant($identitySecret,
            ['identity.principals.validate', 'identity.principal.resolve'])]);
        $this->env('COMMUNITY_IDENTITY_URL', $identityUrl);
        $this->env('COMMUNITY_IDENTITY_CREDENTIAL', $identitySecret);
        $this->env('EDUFY_WIRE_CONTRACTS', dirname(__DIR__, 6).'/contracts');
        $this->secret = bin2hex(random_bytes(24));
        $this->moderation = $this->owners->serve('moderation', [$this->grant($this->secret,
            ['moderation.prescreen.request', 'moderation.prescreen.status', 'moderation.held_message_reports.open'])]);
        $this->client = $this->wire();
        $this->gate = new HttpPrescreenGate($this->client, $this->context(...));
        $this->app->instance(PrescreenGate::class, $this->gate);
        $this->app->instance(HeldMessageReports::class, new HttpHeldMessageReports($this->client, $this->context(...)));
        $this->app->instance(FileReferenceVisibility::class, new class implements FileReferenceVisibility
        {
            public function visible(string $accountId, array $fileIds): array
            {
                if (DB::transactionLevel() !== 0) {
                    throw new \LogicException('Files fixture must run outside SQL');
                }

                return array_fill_keys($fileIds, true);
            }
        });
        config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true]);
        app(EventRegistry::class);
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach (['community.application.messengerevents.publish',
            'community.infrastructure.persistence.channelmetastorerepository.create',
            'community.infrastructure.persistence.channelmetastorerepository.findByChatomRef',
            'community.infrastructure.persistence.heldmessagestorerepository.createHeldWithReport',
            'community.infrastructure.persistence.heldmessagestorerepository.markReleased',
            'community.application.gate.messengergate.authorizeConnection',
            'community.application.gate.messengergate.checkScope', 'community.application.policies.agegate.check',
            'community.application.policies.connectionpolicyresolver.findPolicy',
            'community.application.policies.connectionpolicyresolver.findPlatformPolicy'] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
            $catalog['capabilities'][$id]['reason'] = 'I24 isolated native consumer fixture; no production admission.';
        }
        $temporary = TestResourceGuard::storageRoot().'/i24-current-prescreen-'.Str::uuid7();
        $base = $temporary.'/apps/community';
        mkdir($base.'/bootstrap/catalog', 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $file) {
            copy(ServiceCatalog::path($file), $base.'/bootstrap/catalog/'.$file);
        }
        file_put_contents($base.'/bootstrap/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        symlink(dirname(__DIR__, 6).'/contracts', $temporary.'/contracts');
        $this->base = $this->app->basePath();
        $this->app->setBasePath($base);
        $this->app->instance('request', Request::create('/__fixture/current-prescreen', server: [
            'HTTP_X_ACTOR_CREDENTIAL' => $this->account['credential']]));
        Auth::forgetGuards();
        $this->scope(fn () => MessagePolicy::query()->create(['school_id' => $this->school,
            'actor_role' => 'teacher', 'target_role' => 'teacher', 'permission' => 'allowed']));
    }

    protected function tearDown(): void
    {
        $root = dirname(__DIR__, 6).'/storage/hybrid/i24-current-prescreen';
        is_dir($root) || mkdir($root, 0775, true);
        $prefix = $root.'/'.getenv('TEST_RUN_ID').'-'.substr(hash('sha256', $this->nameWithDataSet()), 0, 12);
        foreach (['owner-moderation.log', 'logs/laravel.log'] as $file) {
            $source = getenv('EDUFY_TEST_APP').'/storage/framework/testing/runs/'.getenv('TEST_RUN_ID').'/'.$file;
            if (is_file($source)) {
                copy($source, $prefix.'-'.basename($file));
            }
        }
        $replies = [];
        foreach ($this->history as $exchange) {
            if (isset($exchange['response']) && $exchange['response']->getStatusCode() >= 400) {
                $data = json_decode((string) $exchange['response']->getBody(), true);
                $replies[] = ['status' => $exchange['response']->getStatusCode(), 'code' => $data['code'] ?? null,
                    'outcome' => $data['outcome'] ?? null, 'details' => $data['details'] ?? []];
            }
        }
        file_put_contents($prefix.'-errors.json', json_encode($replies, JSON_THROW_ON_ERROR));
        if ($this->base !== null) {
            $this->app->setBasePath($this->base);
        }
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name.'='.$value);
        }
        Auth::forgetGuards();
        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_real_owner_selects_policy_and_binds_request_replay_content_and_current_status(): void
    {
        $request = $this->request('owner-request');
        $first = $this->gate->screen($request);
        self::assertSame('held', $first['state']);
        self::assertSame($first, $this->gate->screen($request));
        $facts = $this->owner('inspect', $first['case_id']);
        self::assertSame($request['request_id'], $facts['object_id']);
        self::assertSame('community', $facts['owner']);
        self::assertSame(hash('sha256', $request['body']), $facts['content_hash']);
        self::assertSame($facts['current_policy'], $facts['view']['policy_version']);
        self::assertSame(1, $facts['same_object_rows']);
        foreach ($this->history as $exchange) {
            $payload = json_decode((string) $exchange['request']->getBody(), true, flags: JSON_THROW_ON_ERROR)['payload'];
            if (isset($payload['snapshot'])) {
                self::assertArrayNotHasKey('policy_version', $payload);
            }
        }
        $this->unavailable(fn () => $this->gate->screen([...$request, 'body' => 'changed under the same immutable identity']));
        $this->gate->assertCurrentHeld($first['case_id'], $this->school);
        $noncurrent = $this->owner('noncurrent_policy', $first['case_id']);
        self::assertFalse($noncurrent['view']['current']);
        $this->unavailable(fn () => $this->gate->assertCurrentHeld($noncurrent['view']['prescreen_id'], $this->school));
        $wrongScope = (string) Str::uuid7();
        $this->unavailable(fn () => $this->gate->assertCurrentHeld($first['case_id'], $wrongScope));
        $this->owner('supersede', $first['case_id'], ['body' => $request['body']]);
        self::assertFalse($this->owner('inspect', $first['case_id'])['view']['current']);
        $this->unavailable(fn () => $this->gate->assertCurrentHeld($first['case_id'], $this->school));
        $this->unavailable(fn () => $this->gate->screen($request));
    }

    public function test_lost_request_reply_replays_the_same_real_owner_identity_without_another_verdict(): void
    {
        $lose = true;
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapResponse(function ($response) use (&$lose) {
            if ($lose) {
                $lose = false;
                throw new TransferException('Explicit lost owner reply fixture',
                    new \GuzzleHttp\Psr7\Request('POST', $this->moderation.'/internal/v1/prescreen/request'));
            }

            return $response;
        }));
        $gate = new HttpPrescreenGate($this->wire($stack), $this->context(...));
        $request = $this->request('lost-reply');
        $this->unavailable(fn () => $gate->screen($request));
        $result = $gate->screen($request);
        self::assertSame('held', $result['state']);
        self::assertSame(1, $this->owner('inspect', $result['case_id'])['same_object_rows']);
        self::assertSame($result, $gate->screen($request));
    }

    public function test_platform_snapshot_proposal_is_held_by_the_owner_without_school_entitlement(): void
    {
        $before = $this->scope(fn () => HeldMessage::query()->count());
        $result = $this->gate->screen([...$this->request('platform-snapshot'), 'school_id' => null]);
        self::assertSame('held', $result['state']);
        $this->gate->assertCurrentHeld($result['case_id'], null);
        $facts = $this->owner('inspect', $result['case_id'], ['school' => null]);
        self::assertTrue($facts['view']['current']);
        self::assertSame(1, $facts['same_object_rows']);
        self::assertSame($before, $this->scope(fn () => HeldMessage::query()->count()));
    }

    public function test_current_allowed_owner_replay_publishes_once_and_revocation_blocks_new_native_send(): void
    {
        $this->scope(function (): void {
            $driver = app(ChatomMessengerDriver::class);
            $channel = $driver->createChannel(ChannelKind::Group, $this->school, [$this->account['id']]);
            $body = 'explicit current allow fixture';
            $request = $this->nativeRequest($channel, 'allow-once', $body);
            $held = $this->gate->screen($request);
            $this->owner('complete', $held['case_id']);
            self::assertSame('published', $this->gate->screen($request)['state']);
            $first = $driver->send($channel, $this->account['id'], $body, clientMessageId: 'allow-once');
            self::assertSame($first->ref, $driver->send($channel, $this->account['id'], $body, clientMessageId: 'allow-once')->ref);
            self::assertCount(1, $driver->history($channel)->messages);
            $this->owner('revoke', $held['case_id']);
            $this->unavailable(fn () => $driver->send($channel, $this->account['id'], $body, clientMessageId: 'allow-once'));
            self::assertCount(1, $driver->history($channel)->messages);
            // Existing publication withdrawal is not inferred from this failed new admission.
        });
    }

    public function test_native_held_content_and_attachment_binding_release_identity_replay_and_revoke(): void
    {
        $this->scope(function (): void {
            $driver = app(ChatomMessengerDriver::class);
            $channel = $driver->createChannel(ChannelKind::Group, $this->school, [$this->account['id']]);
            $attachments = [['file_id' => (string) Str::uuid7()]];
            $body = 'immutable held original';
            $this->blocked(fn () => $driver->send($channel, $this->account['id'], $body, $attachments, 'held-once'));
            $held = HeldMessage::query()->sole();
            self::assertSame($attachments, $held->attachments);
            self::assertCount(0, $driver->history($channel)->messages);
            $requests = count($this->history);
            foreach ([[$body.' changed', $attachments], [$body, [['file_id' => (string) Str::uuid7()]]]] as [$changedBody, $changedFiles]) {
                try {
                    $driver->send($channel, $this->account['id'], $changedBody, $changedFiles, 'held-once');
                    self::fail('Changed immutable proposal must conflict');
                } catch (ReceiptConflictException) {
                    self::assertCount($requests, $this->history);
                }
            }
            try {
                app(Operations::class)->run(MessengerChatomPlugin::RELEASE, SpaceId::from('default'),
                    ActorRef::of('account', $this->account['id']), new ReleaseHeldCommand($held->id, ChannelId::from($channel->ref),
                        ActorRef::of('account', $this->account['id']), $held->source_hash, $this->school, prescreenId: (string) Str::uuid7()));
                self::fail('A different prescreen identity must not authorize publication');
            } catch (AuthorizationException) {
                self::assertSame(HeldMessageStatus::Held, $held->fresh()->status);
            }
            $released = $driver->releaseHeld($held->id);
            self::assertSame(HeldMessageStatus::Released, $released->status);
            self::assertSame($released->released_message_ref, $driver->releaseHeld($held->id)->released_message_ref);
            $messages = $driver->history($channel)->messages;
            self::assertCount(1, $messages);
            self::assertSame($attachments, $held->fresh()->attachments);
            $this->owner('complete', $held->prescreen_id);
            $this->unavailable(fn () => $driver->releaseHeld($held->id));
            $this->owner('revoke', $held->prescreen_id);
            $this->unavailable(fn () => $driver->releaseHeld($held->id));
            self::assertCount(1, $driver->history($channel)->messages);
        });
    }

    public function test_transactions_and_owner_outage_refuse_http_and_preserve_native_custody(): void
    {
        $this->scope(function (): void {
            $driver = app(ChatomMessengerDriver::class);
            $channel = $driver->createChannel(ChannelKind::Group, $this->school, [$this->account['id']]);
            $this->blocked(fn () => $driver->send($channel, $this->account['id'], 'hold before outage', clientMessageId: 'outage'));
            $held = HeldMessage::query()->sole();
            $requests = count($this->history);
            foreach ([1, 2] as $depth) {
                try {
                    DB::transaction(function () use ($depth, $driver, $channel): void {
                        $send = fn () => $driver->send($channel, $this->account['id'], 'transaction denied', clientMessageId: 'tx');
                        $depth === 2 ? DB::transaction($send) : $send();
                    });
                    self::fail('Ambient transaction must be refused before owner IO');
                } catch (\LogicException) {
                    self::assertCount($requests, $this->history);
                }
            }
            $offline = new HttpPrescreenGate(new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
                new OwnerEndpoint('community', 'moderation', 'http://127.0.0.1:1', $this->secret, true)), $this->context(...));
            $this->app->instance(PrescreenGate::class, $offline);
            $this->unavailable(fn () => $driver->releaseHeld($held->id));
            self::assertSame(HeldMessageStatus::Held, $held->fresh()->status);
            self::assertCount(0, $driver->history($channel)->messages);
        });
    }

    public function test_direct_mapping_reuses_its_school_and_refuses_platform_metadata_with_that_key(): void
    {
        $this->owners->run('school', 'modules/school/Contingent/tests/Fixtures/manual-crisis.php',
            ['school' => $this->school, 'staff' => [['id' => $this->peer, 'position' => 'teacher', 'active' => true]]]);
        $members = [$this->account['id'], $this->peer];
        sort($members, SORT_STRING);
        $key = hash('sha256', json_encode(['v' => 1, 'school' => $this->school, 'members' => $members], JSON_THROW_ON_ERROR));
        $reference = (string) Str::uuid7();
        $this->scope(function () use ($key, $reference): void {
            $meta = ChannelMeta::query()->create([
                'chatom_channel_ref' => $reference, 'school_id' => $this->school,
                'kind' => ChannelKind::Direct, 'direct_key' => $key,
            ]);
            self::assertSame($reference, app(ChatomMessengerDriver::class)->direct($this->account['id'], $this->peer, $this->school)->ref);
            $meta->delete();
        });
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => ChannelMeta::query()->create([
            'chatom_channel_ref' => $reference, 'school_id' => null, 'kind' => ChannelKind::Direct, 'direct_key' => $key,
        ]));
        $this->scope(function (): void {
            try {
                app(ChatomMessengerDriver::class)->direct($this->account['id'], $this->peer, $this->school);
                self::fail('A school direct key must not reuse platform channel metadata.');
            } catch (AuthorizationException $error) {
                self::assertSame('MESSENGER_CHANNEL_UNAVAILABLE', $error->getMessage());
            }
        });
    }

    public function test_history_preserves_own_rows_and_cursor_while_filtering_a_foreign_channel(): void
    {
        $this->scope(function (): void {
            $driver = app(ChatomMessengerDriver::class);
            $channel = $driver->createChannel(ChannelKind::Group, $this->school, [$this->account['id']]);
            $message = function (string $channelId, string $body, int $position): MessageView {
                return new MessageView(
                    id: MessageId::from((string) Str::uuid7()), channel: ChannelId::from($channelId),
                    sender: ActorRef::of('account', $this->account['id']), type: MessageType::Regular,
                    status: MessageStatus::Sent, content: MessageDocument::fromPlainText($body),
                    body: $body, silent: false, replyTo: null, parent: null, reactions: [], clientMessageId: null,
                    position: $position, revision: 1, extraData: null, nodes: [], contributions: [], extra: [],
                    editedAt: null, createdAt: new \DateTimeImmutable, updatedAt: new \DateTimeImmutable,
                );
            };
            $own = $message($channel->ref, 'own', 3);
            $foreign = $message((string) Str::uuid7(), 'foreign', 2);
            $reader = \Mockery::mock(ViewerMessageReader::class);
            $reader->shouldReceive('history')->once()->andReturn(new Page([$own, $foreign], 'next-page'));
            $this->app->instance(ViewerMessageReader::class, $reader);
            $history = $driver->history($channel);
            self::assertSame([['ref' => $own->id->value, 'sender_id' => $this->account['id'], 'body' => 'own',
                'position' => 3, 'revision' => 1, 'moderation_hidden' => false]], $history->messages);
            self::assertSame('next-page', $history->nextCursor);
        });
    }

    private function wire(?HandlerStack $stack = null): WireClient
    {
        $stack ??= HandlerStack::create();
        $stack->push(Middleware::history($this->history));
        $stack->push(Middleware::tap(static function (): void {
            self::assertSame(0, DB::transactionLevel(), 'Moderation HTTP must precede local locks');
        }));

        return new WireClient(new ContractCatalog(dirname(__DIR__, 6).'/contracts'),
            new OwnerEndpoint('community', 'moderation', $this->moderation, $this->secret, true), [], new Client(['handler' => $stack]));
    }

    private function context(string $purpose, ?string $school): CallContext
    {
        return new CallContext(CallContext::uuid(), CallContext::uuid(), ['type' => $school === null ? 'platform' : 'school',
            'owner' => 'moderation', 'id' => $school, 'purpose' => $purpose]);
    }

    private function request(string $id): array
    {
        return ['request_id' => $id, 'body' => 'explicit prescreen fixture', 'subject_type' => 'message',
            'school_id' => $this->school, 'surface' => 'school_messenger', 'minor_surface' => true];
    }

    private function nativeRequest(MessengerChannelRef $channel, string $key, string $body): array
    {
        return [...$this->request(HeldMessageIdentity::request($this->school, $channel->ref, $this->account['id'], $key, $body)), 'body' => $body];
    }

    private function owner(string $action, string $prescreen, array $extra = []): array
    {
        $result = $this->owners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/current-prescreen.php',
            ['action' => $action, 'prescreen' => $prescreen, 'school' => $this->school, 'actor' => $this->account['id'], ...$extra]);
        self::assertSame('moderation_runtime', $result['login']);
        self::assertSame(0, $result['transaction_level']);

        return $result;
    }

    private function scope(callable $operation): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $this->school), $operation);
    }

    private function unavailable(callable $operation): void
    {
        try {
            $operation();
            self::fail('Expected unavailable current verdict');
        } catch (CapabilityUnavailable) {
            self::assertTrue(true);
        }
    }

    private function blocked(callable $operation): void
    {
        try {
            $operation();
            self::fail('A held proposal must not publish');
        } catch (MessageRejectedException) {
            self::assertTrue(true);
        }
    }

    private function grant(string $secret, array $operations): array
    {
        return ['caller' => 'community', 'sha256' => hash('sha256', $secret), 'testing' => true, 'operations' => $operations];
    }

    private function env(string $name, string $value): void
    {
        $this->saved[$name] = getenv($name);
        putenv($name.'='.$value);
    }
}
