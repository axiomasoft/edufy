<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Configuration\Internal\Services\RuntimeDefinitions;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Forum\ForumPlugin;
use Chatom\Forum\ForumSpaceProvider;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\SendMessage;
use Chatom\Messages\Data\ViewerMessageHistory;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Operations\Contracts\Operations;
use Chatom\Operations\Pipeline\Effects;
use Chatom\Operations\Pipeline\Phase;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Lifecycle\ErasureReport;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\ServiceCatalog;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\AdmitsFixtureCapabilities;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Application\Ports\Platform\ErasurePortResult;
use Messenger\Application\Ports\Platform\LifecycleSchoolDirectory;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\HeldMessageVerdict;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\ModerationRecord;
use Messenger\Infrastructure\Chatom\Erasure\PlatformSubjectErasureAuthorizer;
use Messenger\Infrastructure\Chatom\Erasure\TenantSpaceErasureDriver;
use Messenger\Infrastructure\Chatom\FileReferenceDocument;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;
use Messenger\Infrastructure\Chatom\HideMessageCommand;
use Messenger\Infrastructure\Chatom\MessengerChatomPlugin;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\ReleaseHeldCommand;
use Messenger\Infrastructure\Chatom\Stages\ValidateTariffEntitlementStage;
use Messenger\Infrastructure\Erasure\MessengerErasureHandler;
use Psr\Http\Message\RequestInterface;

require_once dirname(__DIR__, 5).'/tools/testing/AdmitsFixtureCapabilities.php';

final class ChatomUpgradeAndPrivacyHidesTest extends ServiceTestCase
{
    use AdmitsFixtureCapabilities;
    use CommittedDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true]);
        app()->register(MessengerChatomServiceProvider::class);
    }

    public function test_cached_config_boots_packman_operations_without_package_routes_or_migration_paths(): void
    {
        $this->artisan('config:cache')->assertSuccessful();
        try {
            $cached = require $this->app->getCachedConfigPath();
            self::assertSame([ForumSpaceProvider::class], $cached['chatom']['spaces']);
            self::assertNull($cached['chatom']['default_space']);
            self::assertFalse($cached['chatom']['route']['enabled']);
            self::assertFalse($cached['packman']['schema']['auto_load_migrations']);

            self::assertSame('1.0.0', (new MessengerChatomPlugin)->manifest()->version);
            $pipelines = app(RuntimeDefinitions::class)->pipelines;
            $phases = [Phase::Authorize, Phase::Lock, Phase::Reauthorize, Phase::Persist];
            foreach ([MessengerChatomPlugin::HIDE, MessengerChatomPlugin::RELEASE] as $operation) {
                $stages = array_values(array_filter($pipelines->get($operation)->stages, static fn ($stage) => $stage->owner === 'edufy.messenger'));
                self::assertSame($phases, array_column($stages, 'phase'));
                self::assertSame([Effects::None, Effects::None, Effects::None, Effects::Db], array_column($stages, 'effects'));
            }
            foreach (['message.send', 'message.edit'] as $operation) {
                $admissions = array_filter($pipelines->get($operation)->stages,
                    static fn ($stage) => $stage->effects === Effects::Admission && $stage->phase === Phase::Authorize
                        && $stage->handler === ValidateTariffEntitlementStage::class);
                self::assertCount(1, $admissions);
            }
            foreach (app('router')->getRoutes() as $route) {
                self::assertFalse(str_starts_with($route->getName() ?? '', 'chatom.'));
            }
            foreach (app('migrator')->paths() as $path) {
                self::assertDoesNotMatchRegularExpression('~/(?:chatom(?:-[^/]+)?)/~', $path);
            }
        } finally {
            $this->artisan('config:clear')->assertSuccessful();
        }
    }

    public function test_private_hide_preserves_peer_history_and_validates_mention_actor_shape(): void
    {
        app()->instance(FileReferenceVisibility::class, new class implements FileReferenceVisibility
        {
            public function visible(string $accountId, array $fileIds): array
            {
                return array_fill_keys($fileIds, true);
            }
        });
        $this->platform(function (): void {
            $space = SpaceId::from('default');
            $author = ActorRef::of('account', (string) Str::uuid7());
            $peer = ActorRef::of('account', (string) Str::uuid7());
            $channel = app(Channels::class)->create(new CreateChannel('edufy_group', $author, $space, members: [$peer]))->id;
            $file = (string) Str::uuid7();
            $ref = FileReferenceDocument::make('A private message', [['file_id' => $file]]);
            $mention = ['type' => 'mention', 'attrs' => ['actorType' => 'account', 'actorId' => $peer->id]];
            $document = new MessageDocument($ref->schemaVersion, [
                ...$ref->content,
                ['type' => 'paragraph', 'content' => [$mention]],
            ]);
            $messages = app(Messages::class);
            $message = $messages->send(new SendMessage($channel, $author, $document, $space))->message;
            self::assertStringContainsString($file, DB::table('chatom_messages')->where('id', $message->id->value)->value('content'));
            self::assertFalse(Schema::hasTable('chatom_attachments'));

            $messages->delete(new DeleteMessage($message->id, $author, DeleteScope::SelfOnly, $message->revision, $space));
            $history = app(ViewerMessageReader::class);
            self::assertCount(0, $history->history(new ViewerMessageHistory($space, $channel, $author))->items);
            self::assertCount(1, $history->history(new ViewerMessageHistory($space, $channel, $peer))->items);
            self::assertTrue(DB::table('chatom_message_hides')->where('message_id', $message->id->value)
                ->where('actor_type', 'account')->where('actor_id', $author->id)->exists());

            $legacy = new MessageDocument($ref->schemaVersion, [[
                'type' => 'paragraph', 'content' => [['type' => 'mention', 'attrs' => ['userId' => $peer->id]]],
            ]]);
            try {
                $messages->send(new SendMessage($channel, $author, $legacy, $space));
                self::fail('Chatom accepted a legacy mention without an actor ID.');
            } catch (MessageRejectedException $e) {
                self::assertSame('content_invalid:mention_missing_actor_id', $e->reason()->code());
            }
        });
    }

    public function test_moderator_hide_and_held_release_commit_through_their_pipelines(): void
    {
        $this->admitFixtureCapabilities('community.application.messengerevents.publish');
        $this->platform(function (): void {
            $space = SpaceId::from('default');
            $reviewer = ActorRef::of('account', (string) Str::uuid7());
            $sender = ActorRef::of('account', (string) Str::uuid7());
            $channel = app(Channels::class)->create(new CreateChannel('edufy_group', $reviewer, $space, members: [$sender]))->id;
            ChannelMeta::query()->create(['chatom_channel_ref' => $channel->value, 'school_id' => null, 'kind' => ChannelKind::Group]);

            $body = 'Reviewed message';
            $clientId = 'held-fixture';
            $request = HeldMessageIdentity::request(null, $channel->value, $sender->id, $clientId, $body);
            $key = HeldMessageIdentity::key(null, $channel->value, $sender->id, $clientId, $request);
            $hash = HeldMessageIdentity::fingerprint($key, $body);
            $prescreenId = (string) Str::uuid7();
            $held = HeldMessage::query()->create([
                'chatom_channel_ref' => $channel->value, 'sender_id' => $sender->id, 'body' => $body, 'school_id' => null,
                'client_message_id' => $clientId, 'source_key' => $key, 'source_hash' => $hash, 'prescreen_request_id' => $request,
                'prescreen_id' => $prescreenId, 'report_id' => (string) Str::uuid7(),
                'status' => HeldMessageStatus::Held, 'verdict' => HeldMessageVerdict::QueueToHuman,
            ]);

            $operations = app(Operations::class);
            $operations->run(MessengerChatomPlugin::RELEASE, $space, $reviewer,
                new ReleaseHeldCommand($held->id, $channel, $reviewer, $hash, null, prescreenId: $prescreenId));
            $held->refresh();
            self::assertSame(HeldMessageStatus::Released, $held->status);
            $message = MessageId::from($held->released_message_ref);
            self::assertSame($body, DB::table('chatom_messages')->where('id', $message->value)->value('body'));

            $operations->run(MessengerChatomPlugin::HIDE, $space, $reviewer, new HideMessageCommand($channel, $message, 1, $reviewer));
            self::assertSame('hidden', DB::table('chatom_messages')->where('id', $message->value)->value('status'));
            self::assertSame($reviewer->id, ModerationRecord::query()->where('chatom_message_ref', $message->value)->value('hidden_by'));
        });
    }

    public function test_space_set_must_be_exact_before_purge_or_receipt(): void
    {
        $subject = (string) Str::uuid7();
        $this->authorize();
        foreach ([
            ['all_spaces', [], 'erasure_required_spaces_missing'],
            ['all_spaces', ['default'], 'erasure_required_spaces_missing'],
            ['default', ['default', 'forum'], 'erasure_out_of_scope_spaces'],
            ['forum', ['forum', ''], 'erasure_out_of_scope_spaces'],
        ] as [$scope, $spaces, $failure]) {
            $driver = new readonly class($spaces) extends TenantSpaceErasureDriver
            {
                public function __construct(private array $spaces) {}

                public function listTenantSpaces(string $tenantId, string $scopeKind): array
                {
                    return $this->spaces;
                }

                public function purgeSubjectInSpace(string $tenantId, string $spaceId, string $subjectUserId, string $authorizationId): array
                {
                    ChatomUpgradeAndPrivacyHidesTest::fail('A scope mismatch reached the purge driver.');
                }
            };
            app()->instance(TenantSpaceErasureDriver::class, $driver);
            $this->assertRefused($this->eraseThroughPort($subject, (string) Str::uuid7(), $scope), $failure);
        }
    }

    public function test_denied_and_held_orders_preserve_messages_and_leave_no_receipt(): void
    {
        $subject = (string) Str::uuid7();
        $defaultMessage = $this->seedMessage('default', $subject);
        $forumMessage = $this->seedMessage('forum', $subject, 'hidden');
        $request = (string) Str::uuid7();

        $this->authorize(authorized: false);
        $this->assertRefused($this->eraseThroughPort($subject, $request), 'subject_erasure_denied');

        $this->authorize(held: true);
        $this->assertRefused($this->eraseThroughPort($subject, $request), 'legal_hold_active', held: 1);

        $this->authorize();
        $this->assertRefused($this->eraseThroughPort($subject, $request), 'legal_hold_active', held: 1, scanned: 2);
        self::assertTrue(DB::table('chatom_messages')->where('id', $defaultMessage)->exists());
        self::assertTrue(DB::table('chatom_forum_messages')->where('id', $forumMessage)->exists());
        self::assertSame(0, DB::table('chatom_receipts')->where('operation', 'edufy.subject-erasure')->count());
    }

    public function test_exact_scope_purges_records_and_persists_an_idempotent_completion(): void
    {
        $this->authorize();
        app()->instance(LifecycleSchoolDirectory::class, new class implements LifecycleSchoolDirectory
        {
            public function schoolIds(): iterable
            {
                return [];
            }
        });

        $subject = (string) Str::uuid7();
        $default = $this->seedMessage('default', $subject);
        $forum = $this->seedMessage('forum', $subject);
        $this->seedHide('chatom_message_hides', $default, $subject);
        $this->seedHide('chatom_forum_message_hides', $forum, $subject);

        $request = (string) Str::uuid7();
        $report = $this->eraseThroughHandler($subject, $request, 'all_spaces');
        self::assertSame('anonymize', $report->action);
        self::assertSame(['host_rows_anonymized' => 0, 'port_not_implemented' => 0, 'port_failed' => 0, 'port_erased' => 6], $report->counts);
        self::assertSame(['default', 'forum'], json_decode(DB::table('msg_erasure_receipts')->where('request_id', $request)->value('spaces_scanned'), true));
        foreach (['chatom' => $default, 'chatom_forum' => $forum] as $prefix => $message) {
            self::assertFalse(DB::table($prefix.'_messages')->where('id', $message)->exists());
            self::assertFalse(DB::table($prefix.'_message_hides')->where('message_id', $message)->exists());
            self::assertSame('resource_purged', DB::table($prefix.'_receipts')->where('resource_id', $message)->value('retention'));
        }
        self::assertEquals($report, $this->eraseThroughHandler($subject, $request, 'all_spaces'));
        self::assertSame(1, DB::table('msg_erasure_receipts')->count());

        $narrowSubject = (string) Str::uuid7();
        $narrowRequest = (string) Str::uuid7();
        $default = $this->seedMessage('default', $narrowSubject);
        $forum = $this->seedMessage('forum', $narrowSubject);
        $narrow = $this->eraseThroughHandler($narrowSubject, $narrowRequest, 'default');
        self::assertSame(['host_rows_anonymized' => 0, 'port_not_implemented' => 0, 'port_failed' => 0, 'port_erased' => 3], $narrow->counts);
        self::assertFalse(DB::table('chatom_messages')->where('id', $default)->exists());
        self::assertTrue(DB::table('chatom_forum_messages')->where('id', $forum)->exists());
        self::assertSame(['default'], json_decode(DB::table('msg_erasure_receipts')->where('request_id', $narrowRequest)->value('spaces_scanned'), true));
    }

    private function authorize(bool $authorized = true, bool $held = false): void
    {
        $mock = new MockHandler;
        $client = new Client(['handler' => static function (RequestInterface $request, array $options) use ($mock, $authorized, $held) {
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('/internal/v1/subject-erasure/authorize', $request->getUri()->getPath());
            $input = json_decode((string) $request->getBody(), true);
            $mock->append(new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $input['operation_id'], 'status' => 'done', 'revision' => null,
                'data' => ['result' => $input['payload'] + [
                    'authorized' => $authorized, 'held' => $held,
                    'authorization_id' => $authorized ? $input['payload']['request_id'] : null,
                    'expires_at' => now()->addHour()->toImmutable()->toIso8601ZuluString(),
                    'holds' => $held ? [['hold_id' => (string) Str::uuid7(), 'reason' => 'legal_hold']] : [],
                ]],
            ], JSON_THROW_ON_ERROR)));

            return $mock($request, $options);
        }]);
        $wire = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('community', 'platform', 'http://platform.test', str_repeat('s', 32), testing: true), http: $client);
        app()->instance(PlatformSubjectErasureAuthorizer::class, new PlatformSubjectErasureAuthorizer($wire));
    }

    private function eraseThroughPort(string $subject, string $request, string $scope = 'all_spaces'): ErasurePortResult
    {
        return $this->withErasureAdmission(fn () => app(MessengerPort::class)->erase($subject, $request, $scope));
    }

    private function eraseThroughHandler(string $subject, string $request, string $scope): ErasureReport
    {
        $handlerClass = app(LocalLifecycleRegistry::class)->snapshot()['erasures']['msg_host']['handler'];
        $handler = app($handlerClass);
        self::assertInstanceOf(MessengerErasureHandler::class, $handler);

        return $this->withErasureAdmission(fn () => $handler->erase($subject, requestId: $request, scopeKind: $scope));
    }

    private function withErasureAdmission(callable $action): mixed
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach ([
            'community.infrastructure.drivers.messengerdrivermanager.erase',
            'community.infrastructure.erasure.messengererasurehandler.erase',
        ] as $id) {
            $catalog['capabilities'][$id]['available'] = true;
        }

        $base = TestResourceGuard::storageRoot().'/messenger-erasure-'.Str::uuid7();
        $directory = $base.'/bootstrap/catalog';
        mkdir($directory, 0700, true);
        foreach (['modules.json', 'data-ownership.json'] as $name) {
            copy(ServiceCatalog::path($name), $directory.'/'.$name);
        }
        file_put_contents($directory.'/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));

        $original = $this->app->basePath();
        $this->app->setBasePath($base);
        try {
            return $this->platform($action);
        } finally {
            $this->app->setBasePath($original);
        }
    }

    private function platform(callable $action): mixed
    {
        return app(TenantContext::class)->runFor(TenantKey::platform(), $action);
    }

    private function assertRefused(ErasurePortResult $result, string $reason, int $held = 0, int $scanned = 0): void
    {
        self::assertTrue($result->implemented);
        self::assertFalse($result->success);
        self::assertSame($reason, $result->failureReason);
        self::assertSame(['spaces_scanned' => $scanned, 'messages_purged' => 0, 'tombstones_written' => 0, 'held' => $held], $result->counts);
        self::assertSame(0, DB::table('msg_erasure_receipts')->count());
    }

    private function seedMessage(string $space, string $subject, string $status = 'sent'): string
    {
        $prefix = $space === 'default' ? 'chatom' : 'chatom_forum';
        $channel = (string) Str::uuid7();
        $message = (string) Str::uuid7();
        DB::table($prefix.'_channels')->insert([
            'id' => $channel, 'type' => $space === 'default' ? 'edufy_group' : ForumPlugin::TYPE,
            'created_by_type' => 'account', 'created_by_id' => $subject,
        ]);
        DB::table($prefix.'_messages')->insert([
            'id' => $message, 'channel_id' => $channel, 'sender_type' => 'account', 'sender_id' => $subject,
            'position' => 1, 'position_source' => 'commit', 'type' => 'regular', 'status' => $status,
            'body' => 'Subject content', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $message;
    }

    private function seedHide(string $table, string $message, string $subject): void
    {
        DB::table($table)->insert(['message_id' => $message, 'actor_type' => 'account', 'actor_id' => $subject, 'created_at' => now()]);
    }
}
