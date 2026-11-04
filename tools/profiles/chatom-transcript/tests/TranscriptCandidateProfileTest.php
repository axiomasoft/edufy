<?php

declare(strict_types=1);

namespace Messenger\CandidateTests;

use AgenTools\Chatom\Bridge\BridgeKeys;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Lifecycle\SourceLifecycle;
use AgenTools\Chatom\Platform\PostgresDeliveryOwner;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptProjector;
use AgenTools\Chatom\TranscriptServiceProvider;
use AgenTools\Chatom\UnavailableOwners;
use AgenToolsPlatform\Chatom\NativeHistory;
use AgenToolsPlatform\Chatom\TranscriptBinding;
use AgenToolsPlatform\Core\Common\CanonicalHasher;
use AgenToolsPlatform\Core\Common\CanonicalJson;
use AgenToolsPlatform\Core\Common\ContractViolation;
use AgenToolsPlatform\Core\Common\ErrorCode;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Common\UtcInstant;
use AgenToolsPlatform\Core\Context\History\SourceStatus;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Postgres\Delivery\DeliveryRepository;
use AgenToolsPlatform\Postgres\Migrator;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\Authorizer;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\ArchiveChannel;
use Chatom\Channels\Data\ChannelId;
use Chatom\Channels\Data\CreateChannel;
use Chatom\Channels\Data\FindChannel;
use Chatom\Channels\Data\UnarchiveChannel;
use Chatom\Channels\Enums\ChannelAction;
use Chatom\ChatomServiceProvider;
use Chatom\Configuration\Testing\ChatomConfig;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Documents\Exceptions\NodePayloadException;
use Chatom\Errors\Exceptions\ChatomException;
use Chatom\Members\Contracts\Members;
use Chatom\Members\Data\AddMember;
use Chatom\Members\Data\ChangeMemberRole;
use Chatom\Members\Data\FindMember;
use Chatom\Members\Data\RemoveMember;
use Chatom\Members\Enums\MemberRole;
use Chatom\Messages\Contracts\Messages;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\DeleteMessage;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Enums\DeleteScope;
use Chatom\Messages\Exceptions\MessageRejectedException;
use Chatom\Messages\Models\Message;
use Chatom\Operations\Exceptions\ReceiptConflictException;
use Chatom\Outbox\Data\OutboxRecord;
use Chatom\Outbox\DeliveryWriter;
use Chatom\Plugins\Contracts\DriverFactory;
use Chatom\Plugins\Contracts\Plugin;
use Chatom\Plugins\Enums\DriverKind;
use Chatom\Plugins\PluginManifest;
use Chatom\Plugins\PluginRegistrar;
use Chatom\Plugins\Plugins;
use Chatom\Realtime\Contracts\BroadcastDriver;
use Chatom\Schema\Internal\Services\SchemaStepRunner;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Data\SpaceId;
use Closure;
use Composer\InstalledVersions;
use DateTimeImmutable;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\LocalEventBus;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Outbox\Relay;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Messenger\Application\ChatTranscript\BindTranscript;
use Messenger\Application\Holding\ReleaseHeldMessage;
use Messenger\Application\Ports\Ai\TranscriptAuthority;
use Messenger\Application\Ports\Content\ContentReferenceVisibility;
use Messenger\Application\Ports\Moderation\HeldMessageReports;
use Messenger\Application\Ports\Moderation\PrescreenGate;
use Messenger\Application\Ports\School\ClassTeachingReader;
use Messenger\Application\Ports\School\ClubLeadership;
use Messenger\Application\Ports\School\ClubMembershipReader;
use Messenger\Application\Ports\School\JournalStudentReader;
use Messenger\Application\Ports\School\SchoolClassReader;
use Messenger\Application\Ports\School\SchoolMembershipReader;
use Messenger\Application\Ports\Transcript\TranscriptMemberAccess;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerPort;
use Messenger\Domain\Enums\HeldMessageStatus;
use Messenger\Domain\Enums\MessagePermission;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Domain\Models\MessagePolicy;
use Messenger\Infrastructure\Chatom\ContentSectionReference;
use Messenger\Infrastructure\Chatom\FileReferenceProjector;
use Messenger\Infrastructure\Chatom\HeldMessageIdentity;
use Messenger\Infrastructure\Chatom\HideMessageStage;
use Messenger\Infrastructure\Chatom\HttpPrincipalDirectory;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Messenger\Infrastructure\Chatom\MessengerTranscriptServiceProvider;
use Messenger\Infrastructure\Chatom\NativeMessengerEvents;
use Messenger\Infrastructure\Chatom\PrincipalActorProvider;
use Messenger\Infrastructure\Chatom\ReleaseHeldStage;
use Messenger\Infrastructure\Chatom\TranscriptChannelAccess;
use Messenger\Infrastructure\Chatom\TranscriptHostAuthorization;
use Messenger\Infrastructure\Chatom\TranscriptOwnerVisibility;
use Messenger\Infrastructure\Chatom\TranscriptTextFactory;
use Messenger\Infrastructure\Chatom\TranscriptTextServiceProvider;
use Messenger\Infrastructure\Chatom\TranscriptTextSettings;
use Messenger\Infrastructure\Clients\Moderation\HttpHeldMessageReports;
use Messenger\Infrastructure\Clients\Moderation\HttpPrescreenGate;
use Messenger\Infrastructure\Clients\School\HttpClubReaders;
use Messenger\Infrastructure\Clients\School\HttpSchoolCoreReaders;
use Messenger\MessengerServiceProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

require_once __DIR__.'/TranscriptCleanupProfile.php';

/** Explicit candidate profile only. The standard installed community vendor is never changed. */
final class TranscriptCandidateProfileTest extends ServiceTestCase
{
    use TranscriptCleanupProfile;

    private const string SCHOOL = '01920000-0000-7000-8000-000000000011';

    private const string OTHER_SCHOOL = '01920000-0000-7000-8000-000000000012';

    private const string OWNER = '01920000-0000-7000-8000-000000000001';

    private const string PEER = '01920000-0000-7000-8000-000000000002';

    private const string MERGE_OWNER = '01920000-0000-7000-8000-000000000003';

    private const string CHILD = '01920000-0000-7000-8000-000000000004';

    private const string OTHER_CHILD = '01920000-0000-7000-8000-000000000005';

    private const string PARENT = '01920000-0000-7000-8000-000000000006';

    private OwnerApplications $owners;

    private OwnerApplications $schoolOwners;

    private OwnerApplications $moderationOwners;

    private string $prescreenScenario;

    private string $moderationCredential;

    private array $credentials = [];

    private string $identitySchoolSecret;

    private string $identityFilesSecret;

    private string $identityAiSecret;

    private string $schoolAiSecret;

    private string $identityContentSecret;

    private string $schoolContentSecret;

    private string $moderationContentSecret;

    public function test_installed_tuple_and_actual_messengerport_report_the_open_host_gate(): void
    {
        self::assertTrue(InstalledVersions::isInstalled('edufy/messenger-transcript'));
        self::assertStringStartsWith(base_path('vendor/edufy/messenger-transcript/src/'),
            (new ReflectionClass(TranscriptTextFactory::class))->getFileName());
        self::assertFalse($this->app->bound(TranscriptMemberAccess::class));
        foreach ([DeliveryWriter::class, PostgresDeliveryOwner::class, DeliveryRepository::class] as $class) {
            self::assertStringStartsWith(base_path('vendor/'), (new ReflectionClass($class))->getFileName());
        }
        self::assertSame('v13.35.0', InstalledVersions::getPrettyVersion('laravel/framework'));
        self::assertSame('2.6.0', InstalledVersions::getPrettyVersion('opis/json-schema'));
        self::assertFileDoesNotExist(base_path('vendor/axiomasoft/chatom/.git'));
        config(['messenger.driver' => 'chatom']);
        $port = app(MessengerPort::class);
        self::assertInstanceOf(MessengerPort::class, $port);
        // This is negative readiness evidence. It must never be counted as an R1–R12 host success.
        $this->expectException(CapabilityUnavailable::class);
        $port->createChannel(ChannelKind::Group, null, ['01920000-0000-7000-8000-000000000001']);
    }

    public function test_schema_upgrade_doctor_rollback_and_uninstall_on_the_guarded_host_database(): void
    {
        $directory = storage_path('candidate-chatom-migrations');
        config([
            'chatom.migrations.path' => $directory,
            'chatom.route.enabled' => false,
            'chatom.actors.providers' => [PrincipalActorProvider::class],
            // Schema compilation requires a model even with the actual non-Eloquent PrincipalActorProvider.
            // No identity model/table is imported or queried by this schema-only profile.
            'chatom.actors.user_model' => Model::class,
        ]);
        $this->app->register(TranscriptServiceProvider::class);
        $this->app->register(ChatomServiceProvider::class);
        self::assertSame(0, Artisan::call('chatom:schema:sync', ['--space' => 'default', '--json' => true]), Artisan::output());
        $core = dirname((new ReflectionClass(ChatomServiceProvider::class))->getFileName(), 2).'/database/migrations';
        $files = $this->app['migrator']->getMigrationFiles([$core, $directory]);
        $old = array_values(array_filter($files, static fn (string $path): bool => basename($path) < '2026_10_24'));
        self::assertNotEmpty($old);
        self::assertSame(0, Artisan::call('migrate', ['--path' => $old, '--realpath' => true, '--force' => true]), Artisan::output());
        self::assertTrue(Schema::hasTable('chatom_messages'));
        self::assertFalse(Schema::hasTable('chatom_outbox_deliveries'));
        self::assertSame(0, Artisan::call('migrate', ['--path' => [$core, $directory], '--realpath' => true, '--force' => true]), Artisan::output());
        self::assertTrue(Schema::hasTable('chatom_outbox_deliveries'));
        self::assertTrue(Schema::hasTable('chatom_agentools_cleanup_receipts'));
        self::assertSame(0, Artisan::call('chatom:schema:doctor', ['--space' => 'default', '--json' => true]), Artisan::output());
        self::assertSame(0, Artisan::call('migrate:rollback', ['--path' => [$core, $directory], '--realpath' => true, '--force' => true]), Artisan::output());
        self::assertTrue(Schema::hasTable('chatom_messages'));
        self::assertFalse(Schema::hasTable('chatom_outbox_deliveries'));
        self::assertSame(0, Artisan::call('migrate', ['--path' => [$core, $directory], '--realpath' => true, '--force' => true]), Artisan::output());
        self::assertSame(1, Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'core', '--force' => true]), Artisan::output());
        self::assertTrue(Schema::hasTable('chatom_messages'));
        self::assertSame(0, Artisan::call('chatom:schema:uninstall', ['--space' => 'default', '--component' => 'agentools_chatom', '--force' => true]), Artisan::output());
        self::assertFalse(Schema::hasTable('chatom_agentools_cleanup_receipts'));
        // Core remains registered by this profile; its dependency guard is not weakened to permit removal.
        self::assertSame(0, Artisan::call('chatom:schema:doctor', ['--space' => 'default', '--json' => true]), Artisan::output());
    }

    public function test_actual_port_uses_principal_ids_native_receipts_and_current_school_scope(): void
    {
        $this->nativeHost();
        foreach ([FileReferenceProjector::class,
            HideMessageStage::class,
            ReleaseHeldStage::class,
            NativeMessengerEvents::class] as $class) {
            self::assertInstanceOf($class, app($class));
        }
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $first = $port->send($channel, self::OWNER, 'SYNTHETIC-HOST-TEXT', clientMessageId: 'host-replay');
            self::assertSame($first->ref, $port->send($channel, self::OWNER, 'SYNTHETIC-HOST-TEXT', clientMessageId: 'host-replay')->ref);

            try {
                $port->send($channel, self::OWNER, 'CHANGED-HOST-TEXT', clientMessageId: 'host-replay');
                self::fail('Changed native client key was accepted');
            } catch (ReceiptConflictException) {
                self::assertCount(1, $port->history($channel)->messages);
            }
            $message = Message::query()->findOrFail($first->ref);
            self::assertSame('account', $message->sender_type);
            self::assertSame(self::OWNER, $message->sender_id);
            self::assertFalse(Schema::hasTable('identity_users'));
            self::assertSame('community_runtime', DB::selectOne('SELECT session_user AS login')->login);

            try {
                OwnerRuntimeFixture::foreignRead('identity.users');
                self::fail('Community read Identity tables');
            } catch (QueryException) {
                self::assertTrue(true);
            }
            $this->school(self::OTHER_SCHOOL, function () use ($port, $channel): void {
                try {
                    $port->history($channel);
                    self::fail('Foreign school history allowed');
                } catch (AuthorizationException) {
                    self::assertTrue(true);
                }

                try {
                    $port->send($channel, self::OWNER, 'FOREIGN');
                    self::fail('Foreign school send allowed');
                } catch (AuthorizationException) {
                    self::assertTrue(true);
                }
            });
        });
    }

    public function test_files_object_visibility_rechecks_current_owner_authority_and_revision(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-PRIVATE-FILE-OBJECT');
            $secret = bin2hex(random_bytes(32));
            config(['community.wire.credentials' => [['caller' => 'files', 'sha256' => hash('sha256', $secret),
                'testing' => true, 'operations' => ['community.visibility.check']]]]);
            $kernel = app(WireKernel::class);
            $envelope = ['operation_id' => CallContext::uuid(), 'correlation_id' => CallContext::uuid(), 'causation_id' => null,
                'actor_credential' => null, 'reason' => null,
                'scope' => ['type' => 'school', 'owner' => 'community', 'id' => self::SCHOOL, 'purpose' => 'downloads.authorize'],
                'payload' => ['object_type' => 'messenger_message', 'object_id' => $message->ref, 'account_id' => self::PEER]];
            $ask = static function (array $changes = []) use ($kernel, $envelope, $secret): array {
                $response = $kernel->handle('POST', '/internal/v1/visibility/check', ['authorization' => 'Bearer '.$secret],
                    json_encode(array_replace_recursive($envelope, $changes), JSON_THROW_ON_ERROR));
                self::assertSame(200, $response->status, json_encode($response->body));
                $wire = json_encode($response->body, JSON_THROW_ON_ERROR);
                foreach (['SYNTHETIC-PRIVATE-FILE-OBJECT', $secret] as $private) {
                    self::assertStringNotContainsString($private, $wire);
                }

                return json_decode($wire, true, flags: JSON_THROW_ON_ERROR)['data']['result'];
            };
            $granted = ['visible' => true, 'revision' => Message::query()->findOrFail($message->ref)->revision];
            $denied = ['visible' => false, 'revision' => 0];
            self::assertSame($granted, $ask());
            self::assertSame($denied, $ask(['scope' => ['id' => self::OTHER_SCHOOL]]));
            self::assertSame($denied, $ask(['scope' => ['type' => 'platform', 'id' => null]]));
            self::assertSame($denied, $ask(['payload' => ['object_type' => 'unknown']]));
            self::assertSame($denied, $ask(['scope' => ['purpose' => 'arbitrary_grant']]));
            self::assertSame($denied, $ask(['scope' => ['purpose' => 'attach_file.attach']]));
            self::assertSame($granted, $ask(['scope' => ['purpose' => 'attach_file.attach'], 'payload' => ['account_id' => self::OWNER]]));
            $this->principal(self::PEER, self::SCHOOL);
            $peerMessage = $port->send($channel, self::PEER, 'SYNTHETIC-WRITE-FILE-OBJECT');
            $this->principal(self::OWNER, self::SCHOOL);
            $peer = ActorRef::of('account', self::PEER);
            $member = app(Members::class)->find(new FindMember(ChannelId::from($channel->ref), $peer, SpaceId::from('default')));
            self::assertNotNull($member);
            $guest = app(Members::class)->changeRole(new ChangeMemberRole(channel: ChannelId::from($channel->ref),
                member: $peer, role: MemberRole::Guest, expectedRevision: $member->revision,
                actor: ActorRef::of('account', self::OWNER), space: SpaceId::from('default')));
            self::assertSame($granted, $ask(['payload' => ['object_id' => $peerMessage->ref]]));
            self::assertSame($denied, $ask(['scope' => ['purpose' => 'attach_file.attach'], 'payload' => ['object_id' => $peerMessage->ref]]));
            app(Members::class)->changeRole(new ChangeMemberRole(channel: ChannelId::from($channel->ref),
                member: $peer, role: MemberRole::Member, expectedRevision: $guest->revision,
                actor: ActorRef::of('account', self::OWNER), space: SpaceId::from('default')));
            $this->schoolOwner('revoke_staff', self::PEER);

            try {
                self::assertSame($denied, $ask());
            } finally {
                $this->schoolOwner('seed_staff', self::PEER);
            }
            self::assertSame($granted, $ask());
            $this->identity('account_block', self::PEER);

            try {
                self::assertSame($denied, $ask());
            } finally {
                $this->identity('restore_account', self::PEER);
            }
            self::assertSame($granted, $ask());
            $port->removeMember($channel, self::PEER);
            self::assertSame($denied, $ask());
            $port->addMember($channel, self::PEER);
            self::assertSame($granted, $ask());
            $port->hide($channel, $message, self::OWNER);
            self::assertSame($denied, $ask());
            self::assertSame($denied, $ask(['payload' => ['account_id' => self::OWNER]]));
            self::assertNotContains($message->ref, array_column($port->history($channel)->messages, 'ref'));
        });
    }

    public function test_actual_files_references_remain_private_and_follow_owner_revocation(): void
    {
        $this->nativeHost();
        $this->filesHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $source = $port->send($channel, self::OWNER, 'SYNTHETIC-FILE-CARRIER');
            $file = $this->filesOwner('create', $source->ref);
            $other = $this->filesOwner('create', $source->ref);
            $attachments = [['file_id' => $file['id']]];
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-FILE-REFERENCE', $attachments, 'file-strict-replay');
            self::assertSame($message->ref, $port->send($channel, self::OWNER, 'SYNTHETIC-FILE-REFERENCE', $attachments, 'file-strict-replay')->ref);

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-FILE-REFERENCE', [['file_id' => $other['id']]], 'file-strict-replay');
                self::fail('A changed file reference reused a strict client key');
            } catch (ReceiptConflictException) {
                self::assertCount(2, $port->history($channel)->messages);
            }
            $canonical = json_encode(Message::query()->findOrFail($message->ref)->content, JSON_THROW_ON_ERROR);
            self::assertStringContainsString($file['id'], $canonical);
            foreach (['SYNTHETIC-FILES-OWNER-BYTES', 'SYNTHETIC-OWNER-FILE.txt', 'storage_key', 'download_receipt'] as $private) {
                self::assertStringNotContainsString($private, $canonical);
            }
            self::assertSame($attachments, $port->history($channel)->messages[0]['attachments']);
            $this->principal(self::PEER, self::SCHOOL);
            $history = $port->history($channel)->messages;
            self::assertSame($attachments, $history[0]['attachments']);
            self::assertStringNotContainsString($file['id'], $history[0]['body']);
            self::assertStringContainsString('[File]', $history[0]['body']);
            $this->principal(self::OWNER, self::SCHOOL);
            $port->hide($channel, $source, self::OWNER);
            $this->principal(self::PEER, self::SCHOOL);
            $history = $port->history($channel)->messages;
            self::assertCount(1, $history);
            self::assertSame([], $history[0]['attachments']);
            self::assertStringNotContainsString($file['id'], json_encode($history, JSON_THROW_ON_ERROR));
            $before = $this->admissionState();

            try {
                $port->send($channel, self::PEER, 'SYNTHETIC-REVOKED-FILE', $attachments);
                self::fail('A revoked source file was published');
            } catch (MessageRejectedException) {
                self::assertSame($before, $this->admissionState());
            }
            self::assertFalse(Schema::hasTable('att_files'));
        });
    }

    public function test_typed_transcript_file_grants_use_actual_files_owner_and_deny_other_ref_owners(): void
    {
        $this->app->register(TranscriptServiceProvider::class);
        $this->nativeHost(transcript: true);
        $this->filesHost();
        self::assertInstanceOf(UnavailableOwners::class, app(OwnerVisibility::class));
        $this->app->register(MessengerTranscriptServiceProvider::class);
        self::assertInstanceOf(TranscriptOwnerVisibility::class, app(OwnerVisibility::class));
        self::assertStringStartsWith(base_path('vendor/edufy/messenger-transcript/'), (new ReflectionClass(app(OwnerVisibility::class)))->getFileName());
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $source = $port->send($channel, self::OWNER, 'SYNTHETIC-TYPED-FILE-CARRIER');
            $file = $this->filesOwner('create', $source->ref);
            $refs = array_map(static fn (string $owner): SourceReference => SourceReference::fromArray([
                'owner' => $owner, 'id' => $file['id'],
            ]), ['files', 'knowledge', 'artifacts', 'actions']);
            $refs[] = SourceReference::fromArray(['owner' => 'files', 'id' => 'not-an-owner-uuid']);
            $denied = array_fill_keys(array_map(static fn (SourceReference $ref): string => $ref->key(), $refs), false);
            $allowed = array_replace($denied, [$refs[0]->key() => true]);
            $access = app(SourceAccess::class);
            $ask = static fn (string $actor = self::OWNER, string $type = 'account', string $space = 'default'): array => $access->visible(
                SpaceId::from($space), ActorRef::of($type, $actor), $refs);
            self::assertSame($allowed, $ask());
            // Persisted typed-node fixture for viewer egress only; this is not a trusted AI send/P10 composition.
            $outer = $port->send($channel, self::OWNER, 'SYNTHETIC-TYPED-FILE-PROJECTION');
            $typed = new MessageDocument(1, [['type' => 'extension', 'attrs' => ['ext' => 'agentools.artifact-ref',
                'instanceId' => 'typed-file', 'version' => 2, 'fallbackText' => '[Artifact]', 'disclosure' => 'owner',
                'data' => ['source' => $refs[0]->toArray()]]]]);
            Message::query()->whereKey($outer->ref)->update(['content' => $typed->toArray()]);
            $project = static fn (string $viewer = self::OWNER): array => app(TranscriptProjector::class)->projectForViewer($viewer, [
                ['space' => 'default', 'actorType' => 'account', 'messageId' => $outer->ref, 'instanceId' => 'typed-file'],
            ]);
            self::assertSame([$outer->ref => ['typed-file' => ['source' => $refs[0]->toArray()]]], $project());
            self::assertSame($denied, $ask(type: 'agentools'));
            self::assertSame($denied, $ask(type: 'user'));
            self::assertSame($denied, $ask(space: 'foreign'));
            self::assertSame($denied, $ask(actor: self::PEER));
            $this->school(self::OTHER_SCHOOL, fn () => self::assertSame($denied, $ask()));
            config(['messenger.chatom.enabled' => false]);
            self::assertSame($denied, $ask());
            config(['messenger.chatom.enabled' => true]);
            $this->principal(self::PEER, self::SCHOOL);
            self::assertSame($allowed, $ask(actor: self::PEER));
            self::assertSame([$outer->ref => ['typed-file' => ['source' => $refs[0]->toArray()]]], $project(self::PEER));
            $this->principal(self::OWNER, self::SCHOOL);
            $url = config('messenger.files.url');
            config(['messenger.files.url' => 'http://127.0.0.1:9']);
            self::assertSame($denied, $ask());
            self::assertSame([$outer->ref => ['typed-file' => ['redacted' => true]]], $project());
            config(['messenger.files.url' => $url]);
            self::assertSame($allowed, $ask());
            $port->hide($channel, $source, self::OWNER);
            self::assertSame($denied, $ask());
            self::assertSame([$outer->ref => ['typed-file' => ['redacted' => true]]], $project());
            $this->principal(self::PEER, self::SCHOOL);
            self::assertSame($denied, $ask(actor: self::PEER));
            self::assertSame([$outer->ref => ['typed-file' => ['redacted' => true]]], $project(self::PEER));
            self::assertStringNotContainsString($file['id'], json_encode($project(self::PEER), JSON_THROW_ON_ERROR));
            self::assertFalse(Schema::hasTable('att_files'));
        });
    }

    public function test_published_student_artifact_projection_uses_current_owner_audience_entitlement_and_erasure(): void
    {
        $this->app->register(TranscriptServiceProvider::class);
        $this->classAdmissionHost('minor', transcript: true);
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $platform = new OwnerApplications;
        $commerce = new OwnerApplications;
        $ai = new OwnerApplications;
        $platformSecret = bin2hex(random_bytes(32));
        $commerceSecret = bin2hex(random_bytes(32));
        $platformUrl = $platform->serve('platform', [['caller' => 'ai', 'sha256' => hash('sha256', $platformSecret),
            'testing' => true, 'operations' => ['platform.erasure_review_source.requests']]]);
        $commerceUrl = $commerce->serve('commerce', [['caller' => 'ai', 'sha256' => hash('sha256', $commerceSecret),
            'testing' => true, 'operations' => ['commerce.entitlements.check']]]);
        $environment = $this->aiEnvironment + ['AI_PLATFORM_URL' => $platformUrl, 'AI_PLATFORM_CREDENTIAL' => $platformSecret,
            'AI_COMMERCE_URL' => $commerceUrl, 'AI_COMMERCE_CREDENTIAL' => $commerceSecret];
        $secret = bin2hex(random_bytes(32));
        $url = $ai->serve('ai', [['caller' => 'community', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['ai.artifacts.visibility']]], $environment);
        config(['messenger.ai.url' => $url, 'messenger.ai.credential' => $secret]);
        $this->app->register(MessengerTranscriptServiceProvider::class);
        $this->beforeApplicationDestroyed(static function () use ($platform, $commerce, $ai): void {
            $ai->stop();
            $commerce->stop();
            $platform->stop();
        });
        $entitlement = static fn (bool $enabled): array => $commerce->run('commerce',
            'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php', ['school' => self::SCHOOL, 'enabled' => $enabled]);
        $initialEntitlement = $entitlement(true);
        self::assertSame('commerce_runtime', $initialEntitlement['login']);
        $reviewId = null;
        $this->beforeApplicationDestroyed(function () use ($commerce, $platform, $initialEntitlement, &$reviewId): void {
            $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php',
                ['action' => 'cleanup', 'school' => self::SCHOOL] + $initialEntitlement);

            if ($reviewId !== null) {
                $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-erasure-review.php',
                    ['action' => 'cleanup', 'school' => null, 'student' => self::CHILD, 'id' => $reviewId]);
            }
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);
        });
        $this->school(self::SCHOOL, function () use ($ai, $platform, $environment, $entitlement, &$reviewId): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $artifact = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'create', 'school' => self::SCHOOL, 'student' => self::CHILD], $environment);
            self::assertSame('ai_runtime', $artifact['login']);
            $ref = SourceReference::fromArray(['owner' => 'artifacts', 'id' => $artifact['id']]);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $outer = $port->send($channel, self::CHILD, 'SYNTHETIC-ARTIFACT-EGRESS');
            // Actual projector over a persisted typed reference; this dataset is not P10 artifact generation proof.
            Message::query()->whereKey($outer->ref)->update(['content' => (new MessageDocument(1, [['type' => 'extension',
                'attrs' => ['ext' => 'agentools.artifact-ref', 'instanceId' => 'artifact', 'version' => 2,
                    'fallbackText' => '[Artifact]', 'disclosure' => 'owner', 'data' => ['source' => $ref->toArray()]]]]))->toArray()]);
            $project = static fn (): array => app(TranscriptProjector::class)->projectForViewer(self::CHILD, [
                ['space' => 'default', 'actorType' => 'account', 'messageId' => $outer->ref, 'instanceId' => 'artifact'],
            ]);
            $allowed = [$outer->ref => ['artifact' => ['source' => $ref->toArray()]]];
            $denied = [$outer->ref => ['artifact' => ['redacted' => true]]];
            self::assertSame($allowed, $project());
            self::assertFalse(Schema::hasTable('ai_lesson_summaries'));
            $this->school(self::OTHER_SCHOOL, fn () => self::assertSame($denied, $project()));
            $this->principal(self::CHILD, self::SCHOOL);
            $entitlement(false);
            self::assertSame($denied, $project());
            $entitlement(true);
            self::assertSame($allowed, $project());
            $saved = config('messenger.ai.url');
            config(['messenger.ai.url' => 'http://127.0.0.1:9']);
            self::assertSame($denied, $project());
            config(['messenger.ai.url' => $saved]);
            self::assertSame($allowed, $project());
            $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'audience', 'school' => self::SCHOOL, 'id' => $artifact['id'], 'audience' => 'parent'], $environment);
            self::assertSame($denied, $project());
            $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'audience', 'school' => self::SCHOOL, 'id' => $artifact['id'], 'audience' => 'student'], $environment);
            self::assertSame($allowed, $project());
            $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'suppress', 'school' => self::SCHOOL, 'id' => $artifact['id']], $environment);
            self::assertSame($denied, $project());
            $second = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'create', 'school' => self::SCHOOL, 'student' => self::CHILD], $environment);
            $newRef = SourceReference::fromArray(['owner' => 'artifacts', 'id' => $second['id']]);
            Message::query()->whereKey($outer->ref)->update(['content' => (new MessageDocument(1, [['type' => 'extension',
                'attrs' => ['ext' => 'agentools.artifact-ref', 'instanceId' => 'artifact', 'version' => 2,
                    'fallbackText' => '[Artifact]', 'disclosure' => 'owner', 'data' => ['source' => $newRef->toArray()]]]]))->toArray()]);
            self::assertSame([$outer->ref => ['artifact' => ['source' => $newRef->toArray()]]], $project());
            $review = $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/transcript-erasure-review.php',
                ['school' => null, 'student' => self::CHILD]);
            $reviewId = $review['id'];
            self::assertSame('platform_runtime', $review['login']);
            $blocked = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                ['action' => 'assert_write_blocked', 'school' => self::SCHOOL, 'student' => self::CHILD], $environment);
            self::assertTrue($blocked['blocked']);
            self::assertTrue($blocked['unchanged']);
            self::assertSame($denied, $project());
            self::assertStringNotContainsString($artifact['id'], json_encode($project(), JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('SYNTHETIC-PRIVATE-ARTIFACT-BODY', json_encode($project(), JSON_THROW_ON_ERROR));
        });
    }

    public static function artifactAudienceCases(): array
    {
        return [['summary', 'lesson_summary', 'parent'], ['recommendation', 'recommendations', 'parent'], ['summary', 'lesson_summary', 'teacher']];
    }

    #[DataProvider('artifactAudienceCases')]
    public function test_family_artifact_projection_rechecks_current_relationship_consent_and_commerce(string $kind, string $agentCode, string $audience): void
    {
        $this->app->register(TranscriptServiceProvider::class);
        $family = $this->classAdmissionHost('minor', transcript: true);
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->credentials[self::PARENT] = $this->identity('issue', self::PARENT);
        $viewer = $audience === 'parent' ? self::PARENT : self::OWNER;
        $year = $audience === 'teacher' ? $this->schoolOwner('class_year_current', extra: $family + ['current' => true]) : null;
        $this->aiHost();
        $platform = new OwnerApplications;
        $commerce = new OwnerApplications;
        $ai = new OwnerApplications;
        $platformSecret = bin2hex(random_bytes(32));
        $commerceSecret = bin2hex(random_bytes(32));
        $platformUrl = $platform->serve('platform', [['caller' => 'ai', 'sha256' => hash('sha256', $platformSecret),
            'testing' => true, 'operations' => ['platform.erasure_review_source.requests']]]);
        $commerceUrl = $commerce->serve('commerce', [['caller' => 'ai', 'sha256' => hash('sha256', $commerceSecret),
            'testing' => true, 'operations' => ['commerce.entitlements.check']]]);
        $environment = $this->aiEnvironment + ['AI_PLATFORM_URL' => $platformUrl, 'AI_PLATFORM_CREDENTIAL' => $platformSecret,
            'AI_COMMERCE_URL' => $commerceUrl, 'AI_COMMERCE_CREDENTIAL' => $commerceSecret];
        $secret = bin2hex(random_bytes(32));
        $url = $ai->serve('ai', [['caller' => 'community', 'sha256' => hash('sha256', $secret),
            'testing' => true, 'operations' => ['ai.artifacts.visibility']]], $environment);
        config(['messenger.ai.url' => $url, 'messenger.ai.credential' => $secret]);
        $this->app->register(MessengerTranscriptServiceProvider::class);
        $entitlement = static fn (bool $enabled): array => $commerce->run('commerce',
            'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php',
            ['school' => self::SCHOOL, 'agent_code' => $agentCode, 'enabled' => $enabled]);
        $initial = $entitlement(true);
        $artifact = null;
        $collision = null;

        try {
            $this->school(self::SCHOOL, function () use ($kind, $audience, $viewer, $family, $ai, $environment, $entitlement, &$artifact, &$collision): void {
                $this->principal(self::CHILD, self::SCHOOL);
                $this->policy('parent', 'student', MessagePermission::Allowed);
                $this->policy('student', 'parent', MessagePermission::Allowed);
                $this->policy('student', 'teacher', MessagePermission::Allowed);
                $this->policy('teacher', 'student', MessagePermission::Allowed);
                $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
                $consent = fn (bool $granted): array => $this->identity('transcript_consent', self::CHILD,
                    ['school' => self::SCHOOL, 'type' => 'ai_parent_summary', 'granted' => $granted]);
                $consent(true);
                $artifact = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                    ['action' => 'create', 'school' => self::SCHOOL, 'student' => self::CHILD, 'kind' => $kind, 'audience' => $audience], $environment);
                self::assertSame('ai_runtime', $artifact['login']);
                $ref = SourceReference::fromArray(['owner' => 'artifacts', 'id' => $artifact['id']]);
                $port = app(MessengerPort::class);
                $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD, $viewer]);
                $outer = $port->send($channel, self::CHILD, 'SYNTHETIC-PARENT-ARTIFACT-EGRESS');
                Message::query()->whereKey($outer->ref)->update(['content' => (new MessageDocument(1, [['type' => 'extension',
                    'attrs' => ['ext' => 'agentools.artifact-ref', 'instanceId' => 'artifact', 'version' => 2,
                        'fallbackText' => '[Artifact]', 'disclosure' => 'owner', 'data' => ['source' => $ref->toArray()]]]]))->toArray()]);
                $this->credentials[$viewer] = $this->identity('issue', $viewer);
                $this->principal($viewer, self::SCHOOL);
                $instances = [['space' => 'default', 'actorType' => 'account', 'messageId' => $outer->ref, 'instanceId' => 'artifact']];
                $project = static fn (): array => app(TranscriptProjector::class)->projectForViewer($viewer, $instances);
                $allowed = [$outer->ref => ['artifact' => ['source' => $ref->toArray()]]];
                $denied = [$outer->ref => ['artifact' => ['redacted' => true]]];
                self::assertSame($allowed, $project());
                self::assertFalse(Schema::hasTable('ai_recommendations'));

                if ($kind === 'summary' && $audience === 'parent') {
                    $collision = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                        ['action' => 'create', 'school' => self::SCHOOL, 'student' => self::CHILD,
                            'kind' => 'recommendation', 'collision_with' => $artifact['id']], $environment);
                    self::assertSame($denied, $project());
                    $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php', ['action' => 'cleanup',
                        'school' => self::SCHOOL, 'student' => self::CHILD, 'kind' => 'recommendation', 'id' => $collision['id']], $environment);
                    $collision = null;
                    self::assertSame($allowed, $project());
                }

                if ($audience === 'parent') {
                    $consent(false);
                    self::assertSame($denied, $project());
                    $consent(true);
                    self::assertSame($allowed, $project());
                }
                $entitlement(false);
                self::assertSame($denied, $project());
                $entitlement(true);
                self::assertSame($allowed, $project());
                $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);
                self::assertSame($denied, $project());
                $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
                self::assertSame($allowed, $project());

                if ($audience === 'parent') {
                    self::assertSame(1, $this->identity('revoke_parent_link', self::PARENT, ['link_id' => $family['link_id']])['changed']);
                } else {
                    $this->schoolOwner('class_active', extra: $family + ['active' => false]);
                    self::assertSame($denied, $project());
                    $this->schoolOwner('class_active', extra: $family + ['active' => true]);
                    self::assertSame($allowed, $project());
                    $this->schoolOwner('class_year_current', extra: $family + ['current' => false]);
                    self::assertSame($denied, $project());
                    $this->schoolOwner('class_year_current', extra: $family + ['current' => true]);
                    self::assertSame($allowed, $project());
                    self::assertSame(1, $this->schoolOwner('revoke_teaching', extra: $family)['changed']);
                }
                self::assertSame($denied, $project());
                self::assertSame($denied, app()->build(TranscriptProjector::class)->projectForViewer($viewer, $instances));
                self::assertStringNotContainsString('SYNTHETIC-PRIVATE-ARTIFACT-BODY', json_encode($project(), JSON_THROW_ON_ERROR));
            });
        } finally {
            if (is_array($collision)) {
                $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php', ['action' => 'cleanup', 'kind' => 'recommendation',
                    'school' => self::SCHOOL, 'student' => self::CHILD, 'id' => $collision['id']], $environment);
            }

            if (is_array($artifact)) {
                $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php', ['action' => 'cleanup', 'kind' => $kind,
                    'school' => self::SCHOOL, 'student' => self::CHILD, 'id' => $artifact['id']], $environment);
            }
            $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php',
                ['action' => 'cleanup', 'school' => self::SCHOOL, 'agent_code' => $agentCode] + $initial);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'type' => 'ai_parent_summary', 'granted' => false]);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);

            if ($audience === 'teacher') {
                $this->schoolOwner('class_active', extra: $family + ['active' => true]);
                $this->schoolOwner('restore_teaching', extra: $family);
                $this->schoolOwner('class_year_current', extra: $family + ['current' => $year['previous']]);
            }
            $this->identity('prepare_family', self::PARENT, ['student' => self::CHILD, 'other_student' => self::OTHER_CHILD]);
            $ai->stop();
            $commerce->stop();
            $platform->stop();
        }
    }

    public function test_actual_files_held_release_preserves_refs_and_checks_current_reviewer_grants(): void
    {
        $this->nativeHost();
        $this->filesHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $source = $port->send($channel, self::OWNER, 'SYNTHETIC-HELD-FILE-CARRIER');
            $file = $this->filesOwner('create', $source->ref);
            $attachments = [['file_id' => $file['id']]];
            $this->principal(self::PEER, self::SCHOOL);
            $this->prescreenScenario('held');

            try {
                $port->send($channel, self::PEER, 'SYNTHETIC-HELD-FILE', $attachments, 'held-file-original');
                self::fail('A held file reference was published');
            } catch (MessageRejectedException) {
                self::assertCount(1, $port->history($channel)->messages);
            }
            $held = HeldMessage::query()->where('client_message_id', 'held-file-original')->firstOrFail();
            self::assertSame($attachments, $held->attachments);
            $this->principal(self::OWNER, self::SCHOOL);
            $worker = function (bool $crash) use ($held): Process {
                return new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/held-release-worker.php', json_encode([
                    'held' => $held->id, 'school' => self::SCHOOL, 'credential' => $this->credentials[self::OWNER]['actor_credential'],
                    'crash_after_commit' => $crash,
                ], JSON_THROW_ON_ERROR)], dirname(base_path(), 2), array_replace(getenv(), [
                    'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
                    'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username'),
                ]));
            };
            $crashed = $worker(true);
            self::assertSame(73, $crashed->run(), $crashed->getErrorOutput().$crashed->getOutput());
            $retry = $worker(false);
            self::assertSame(0, $retry->run(), $retry->getErrorOutput().$retry->getOutput());
            $ack = json_decode($retry->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('community_runtime', $ack['login']);
            $released = $held->fresh();
            self::assertSame($released->released_message_ref, $ack['message']);
            self::assertSame(HeldMessageStatus::Released, $released->status);
            self::assertSame($released->released_message_ref, app(ReleaseHeldMessage::class)->execute($held)->released_message_ref);
            self::assertSame($attachments, $port->history($channel)->messages[0]['attachments']);
            self::assertSame(self::PEER, Message::query()->findOrFail($released->released_message_ref)->sender_id);
            self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$released->released_message_ref)->count());
            $this->principal(self::PEER, self::SCHOOL);

            try {
                $port->send($channel, self::PEER, 'SYNTHETIC-HELD-REVOKED-FILE', $attachments, 'held-file-revoked');
                self::fail('A second held file reference was published');
            } catch (MessageRejectedException) {
                self::assertCount(2, $port->history($channel)->messages);
            }
            $held = HeldMessage::query()->where('client_message_id', 'held-file-revoked')->firstOrFail();
            $this->principal(self::OWNER, self::SCHOOL);
            $port->hide($channel, $source, self::OWNER);
            $before = $this->admissionState();
            $this->denies(fn () => app(ReleaseHeldMessage::class)->execute($held));
            self::assertSame($before, $this->admissionState());
            self::assertSame(HeldMessageStatus::Held, $held->fresh()->status);
        });
    }

    public function test_files_references_reject_snapshots_urls_and_unknown_owner_grants_without_publication(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $id = '01920000-0000-7000-8000-000000000099';
            foreach ([[['file_id' => $id, 'url' => 'https://SYNTHETIC-PRIVATE-URL']],
                [['file_id' => $id, 'bytes' => 'SYNTHETIC-PRIVATE-BYTES']],
                [['file_id' => $id, 'name' => 'SYNTHETIC-PRIVATE-NAME']],
                [['file_id' => $id], ['file_id' => $id]], [['file_id' => $id]]] as $attachments) {
                $before = $this->admissionState();

                try {
                    $port->send($channel, self::OWNER, 'SYNTHETIC-INVALID-FILE', $attachments);
                    self::fail('An unvalidated file reference was published');
                } catch (NodePayloadException|MessageRejectedException $failure) {
                    self::assertSame($before, $this->admissionState());
                    self::assertStringNotContainsString('SYNTHETIC-PRIVATE-', $failure->getMessage());
                }
            }
            self::assertSame([], $port->history($channel)->messages);
        });
    }

    public function test_native_history_cursor_keeps_range_while_new_messages_arrive(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $initial = [];
            for ($i = 0; $i < 4; $i++) {
                $initial[] = $port->send($channel, self::OWNER, 'SYNTHETIC-'.$i)->ref;
            }
            $page = $port->history($channel, limit: 2);
            self::assertNotNull($page->nextCursor);
            $new = $port->send($channel, self::OWNER, 'SYNTHETIC-NEW')->ref;
            $rest = $port->history($channel, $page->nextCursor, 2);
            self::assertSame(array_reverse($initial), array_column([...$page->messages, ...$rest->messages], 'ref'));
            self::assertSame($new, $port->history($channel)->messages[0]['ref']);
            self::assertSame(4, count(array_unique(array_column([...$page->messages, ...$rest->messages], 'position'))));
        });
    }

    public function test_warm_driver_rechecks_native_membership_and_school_owner_denial(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->principal(self::PEER, self::SCHOOL);
            self::assertSame([], $port->history($channel)->messages);
            $this->principal(self::OWNER, self::SCHOOL);
            $port->removeMember($channel, self::PEER);
            $this->principal(self::PEER, self::SCHOOL);

            try {
                $port->history($channel);
                self::fail('Revoked native member read');
            } catch (AuthorizationException|ChatomException) {
                self::assertTrue(true);
            }
            $this->principal(self::OWNER, self::SCHOOL);
            self::assertSame(1, $this->schoolOwner('revoke_staff')['changed']);

            try {
                $port->send($channel, self::OWNER, 'REVOKED');
                self::fail('Revoked school member sent');
            } catch (AuthorizationException) {
                self::assertTrue(true);
            }
        });
    }

    public function test_held_and_rejected_prescreen_never_publish_to_native_history_or_outbox(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            foreach (['held', 'rejected'] as $state) {
                $this->prescreenScenario($state);

                try {
                    $port->send($channel, self::OWNER, 'SYNTHETIC-WITHHELD-'.$state, clientMessageId: 'prescreen-'.$state);
                    self::fail('Prescreen bypassed');
                } catch (MessageRejectedException) {
                    self::assertTrue(true);
                }
                $stats = $this->prescreenStats('SYNTHETIC-WITHHELD-'.$state);
                self::assertSame($state, $stats['verdict']);
                self::assertSame('committed', $stats['preparation']);
                self::assertSame($state === 'held' ? 1 : 0, $stats['held']);
                self::assertSame($state === 'held' ? 1 : 0, $stats['alerts']);
                self::assertSame([], $port->history($channel)->messages);
            }
            $this->prescreenScenario('published');
            // A changed upstream answer cannot release an immutable held/rejected
            // decision. A real held-release workflow remains a separate gate.
            foreach (['held', 'rejected'] as $state) {
                try {
                    $port->send($channel, self::OWNER, 'SYNTHETIC-WITHHELD-'.$state, clientMessageId: 'prescreen-'.$state);
                    self::fail('A prior refusal was silently released');
                } catch (MessageRejectedException) {
                    self::assertTrue(true);
                }
            }
            $port->send($channel, self::OWNER, 'SYNTHETIC-PRESCREEN-PUBLISHED', clientMessageId: 'prescreen-allowed');
            self::assertCount(1, $port->history($channel)->messages);
        });
    }

    public function test_direct_identity_includes_school_and_roster_is_frozen(): void
    {
        $this->nativeHost();
        $refs = [];
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            $this->school($school, function () use ($school, &$refs): void {
                $port = app(MessengerPort::class);
                $first = $port->direct(self::OWNER, self::PEER, $school);
                self::assertSame($first->ref, $port->direct(self::PEER, self::OWNER, $school)->ref);
                $refs[] = $first->ref;

                try {
                    $port->removeMember($first, self::PEER);
                    self::fail('Direct roster changed');
                } catch (AuthorizationException) {
                    self::assertTrue(true);
                }
            });
        }
        self::assertNotSame($refs[0], $refs[1]);
    }

    public function test_native_hide_reauthorizes_and_hides_before_history_disclosure(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-MODERATED-TEXT');
            $this->principal(self::PEER, self::SCHOOL);

            try {
                $port->hide($channel, $message, self::PEER);
                self::fail('Member hid another message');
            } catch (AuthorizationException|ChatomException) {
                self::assertTrue(true);
            }
            $this->principal(self::OWNER, self::SCHOOL);
            $port->hide($channel, $message, self::OWNER);
            $revision = Message::query()->findOrFail($message->ref)->revision;
            $port->hide($channel, $message, self::OWNER);
            self::assertSame($revision, Message::query()->findOrFail($message->ref)->revision);
            self::assertSame('hidden', Message::query()->findOrFail($message->ref)->status->value);
            $this->principal(self::PEER, self::SCHOOL);
            self::assertSame([], $port->history($channel)->messages);
            self::assertSame(1, DB::table($this->outbox())->where('event', 'message.hidden')->where('topic', $channel->ref)->count());
        });
    }

    public function test_sql_fault_rolls_back_message_and_outbox_without_text_in_exception(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $before = DB::table($this->outbox())->count();

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-HOST-ROLLBACK', clientMessageId: 'rollback');
                self::fail('Expected SQL fault');
            } catch (RuntimeException $error) {
                self::assertSame('MESSENGER_SEND_UNKNOWN', $error->getMessage());
                self::assertNull($error->getPrevious());
                self::assertStringNotContainsString('SYNTHETIC-HOST-ROLLBACK', (string) $error);
            }
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame([], $port->history($channel)->messages);
            $sent = $port->send($channel, self::OWNER, 'SYNTHETIC-RECOVERED', clientMessageId: 'rollback');
            self::assertSame($sent->ref, $port->history($channel)->messages[0]['ref']);
            self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$sent->ref)->count());
        });
    }

    public function test_warm_port_rechecks_current_connection_policy_before_read_and_send(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $port->send($channel, self::OWNER, 'SYNTHETIC-BEFORE-REVOKE');
            self::assertCount(1, $port->history($channel)->messages);
            MessagePolicy::query()->where('actor_role', 'teacher')->where('target_role', 'teacher')
                ->update(['permission' => MessagePermission::Forbidden]);

            try {
                $port->history($channel);
                self::fail('Policy revoke allowed history');
            } catch (AuthorizationException) {
                self::assertTrue(true);
            }

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-AFTER-REVOKE');
                self::fail('Policy revoke allowed send');
            } catch (AuthorizationException) {
                self::assertTrue(true);
            }
            self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
        });
    }

    public function test_realtime_failure_keeps_native_history_and_retry_uses_one_message_effect(): void
    {
        $this->nativeHost(broadcast: true);
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $transport = app(CandidateBroadcast::class);
            $transport->unavailable = true;
            $logs = [];
            Log::listen(static function (MessageLogged $event) use (&$logs): void {
                $context = array_map(static fn (mixed $value): mixed => $value instanceof Throwable ? (string) $value : $value, $event->context);
                $logs[] = $event->message.json_encode($context, JSON_PARTIAL_OUTPUT_ON_ERROR);
            });
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-TRANSPORT-TEXT', clientMessageId: 'outage');
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]), Artisan::output());
            self::assertStringNotContainsString('SYNTHETIC-TRANSPORT-TEXT', Artisan::output());
            self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
            $table = app(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
            $rows = DB::table($table)->where('consumer_key', 'core.broadcast');
            self::assertGreaterThan(0, $transport->attempts);
            foreach ((clone $rows)->get(['last_error_code', 'last_error_summary']) as $row) {
                self::assertStringNotContainsString('SYNTHETIC-TRANSPORT-TEXT', json_encode($row, JSON_THROW_ON_ERROR));
            }
            $transport->unavailable = false;
            (clone $rows)->where('status', 'pending')->update(['available_at' => now()->subSecond()]);
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]), Artisan::output());
            self::assertSame($message->ref, $port->send($channel, self::OWNER, 'SYNTHETIC-TRANSPORT-TEXT', clientMessageId: 'outage')->ref);
            self::assertCount(1, $port->history($channel)->messages);
            self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$message->ref)->count());
            self::assertStringNotContainsString('SYNTHETIC-TRANSPORT-TEXT', implode("\n", $logs));
        });
    }

    /** @return array<string, array{string}> */
    public static function identityChanges(): array
    {
        return array_combine($changes = ['credential_revoke', 'credential_expire', 'session_revoke', 'session_expire',
            'session_revision', 'principal_revision', 'account_block', 'account_erase', 'account_merge'],
            array_map(static fn (string $action): array => [$action], $changes));
    }

    #[DataProvider('identityChanges')]
    public function test_warm_port_refuses_current_identity_changes_before_read_or_write(string $action): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($action): void {
            // A merged identity is immutable. Give it its own run-owned account;
            // never undo an alias or reuse it as a later canonical fixture.
            $actor = $action === 'account_merge' ? self::MERGE_OWNER : self::OWNER;

            if ($actor === self::MERGE_OWNER) {
                $this->schoolOwner('seed_staff', $actor);
                $this->credentials[$actor] = $this->identity('issue', $actor);
                $this->principal($actor, self::SCHOOL);
            }
            $port = app(MessengerPort::class);
            $directory = app(PrincipalDirectory::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [$actor, self::PEER]);
            $message = $port->send($channel, $actor, 'SYNTHETIC-IDENTITY-BASELINE');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();

            try {
                self::assertTrue($this->identity($action, $actor, extra: array_intersect_key($this->credentials[$actor],
                    array_flip(['credential_id', 'session_id'])))['changed']);
                foreach ([fn () => $port->history($channel), fn () => $port->send($channel, $actor, 'SYNTHETIC-DENIED-IDENTITY')] as $operation) {
                    try {
                        $operation();
                        self::fail('Stale Identity credential allowed disclosure or publication');
                    } catch (AuthorizationException $error) {
                        self::assertSame('MESSENGER_PRINCIPAL_REQUIRED', $error->getMessage());
                    }
                }
                self::assertSame($before, DB::table($this->outbox())->count());
                self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
                self::assertSame($directory, app(PrincipalDirectory::class));
            } finally {
                if ($action !== 'account_merge') {
                    $this->identity('restore_account', $actor);
                }
            }
            $freshActor = $action === 'account_merge' ? self::PEER : $actor;
            $this->credentials[$freshActor] = $this->identity('issue', $freshActor);
            $this->principal($freshActor, self::SCHOOL);
            self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
        });
    }

    /** @return array<string, array{string}> */
    public static function invalidCredentials(): array
    {
        return ['forged' => ['forged'], 'other audience' => ['wrong_audience'], 'missing' => ['missing']];
    }

    #[DataProvider('invalidCredentials')]
    public function test_warm_port_never_reuses_a_prior_principal_for_an_invalid_credential(string $case): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($case): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->send($channel, self::OWNER, 'SYNTHETIC-CREDENTIAL-BASELINE');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();
            $credential = match ($case) {
                'forged' => bin2hex(random_bytes(32)),
                'wrong_audience' => $this->identity('issue', extra: ['audience' => 'school'])['actor_credential'],
                'missing' => '',
            };
            $this->app->make('request')->headers->set('X-Actor-Credential', $credential);
            foreach ([fn () => $port->history($channel), fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-DENIED-CREDENTIAL')] as $operation) {
                try {
                    $operation();
                    self::fail('Invalid credential reused a prior principal');
                } catch (AuthorizationException $error) {
                    self::assertSame('MESSENGER_PRINCIPAL_REQUIRED', $error->getMessage());
                }
            }
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
        });
    }

    public function test_identity_http_outage_after_success_fails_closed_on_the_same_port(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->send($channel, self::OWNER, 'SYNTHETIC-OWNER-OUTAGE');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();
            $this->owners->stop();
            foreach ([fn () => $port->history($channel), fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-DENIED-OUTAGE')] as $operation) {
                try {
                    $operation();
                    self::fail('Identity outage reused a prior principal');
                } catch (CapabilityUnavailable $error) {
                    self::assertNull($error->getPrevious());
                    self::assertStringNotContainsString($this->credentials[self::OWNER]['actor_credential'], (string) $error);
                    self::assertStringNotContainsString('SYNTHETIC-DENIED-OUTAGE', (string) $error);
                }
            }
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
        });
    }

    public function test_real_school_membership_revoke_denies_warm_reads_and_writes(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->send($channel, self::OWNER, 'SYNTHETIC-SCHOOL-CURRENT');
            self::assertCount(1, $port->history($channel)->messages);

            try {
                OwnerRuntimeFixture::foreignRead('school.idt_school_staff');
                self::fail('Community read School tables');
            } catch (QueryException) {
                self::assertTrue(true);
            }
            $before = DB::table($this->outbox())->count();
            self::assertSame(1, $this->schoolOwner('revoke_staff')['changed']);
            $this->denies(fn () => $port->history($channel));
            $this->denies(fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-SCHOOL-DENIED'));
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
        });
    }

    public function test_real_class_teaching_revoke_prevents_disclosure_to_minor_roster(): void
    {
        $this->nativeHost();
        $class = $this->familyClass();
        $this->school(self::SCHOOL, function () use ($class): void {
            $this->policy('teacher', 'student', MessagePermission::Allowed);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER, self::CHILD], classId: $class['class_id']);
            $port->send($channel, self::OWNER, 'SYNTHETIC-CLASS-CURRENT');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();
            self::assertSame(1, $this->schoolOwner('revoke_teaching', extra: ['subject_id' => $class['subject_id']])['changed']);
            self::assertFalse(app(ClassTeachingReader::class)->teaches(self::OWNER, $class['class_id'], self::SCHOOL));
            $this->denies(fn () => $port->history($channel));
            $this->denies(fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-CLASS-DENIED'));
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_real_school_class_from_another_school_is_refused_before_channel_creation(): void
    {
        $this->nativeHost();
        $class = $this->schoolOwner('seed_class');
        $this->school(self::OTHER_SCHOOL, function () use ($class): void {
            $before = DB::table($this->outbox())->count();
            $this->denies(fn () => app(MessengerPort::class)->createChannel(ChannelKind::ClassChannel, self::OTHER_SCHOOL,
                [self::OWNER], classId: $class['class_id']));
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_parent_link_does_not_grant_child_teacher_history_and_revoke_is_current(): void
    {
        $this->nativeHost();
        $class = $this->familyClass();
        $this->school(self::SCHOOL, function () use ($class): void {
            $this->policy('teacher', 'student', MessagePermission::Allowed);
            $this->policy('parent', 'student', MessagePermission::Allowed);
            $port = app(MessengerPort::class);
            $private = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::CHILD], classId: $class['class_id']);
            $port->send($private, self::OWNER, 'SYNTHETIC-CHILD-PRIVATE');
            $this->credentials[self::PARENT] = $this->identity('issue', self::PARENT);
            $this->principal(self::PARENT, self::SCHOOL);
            $this->denies(fn () => $port->history($private));
            $own = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::PARENT, self::CHILD]);
            $port->send($own, self::PARENT, 'SYNTHETIC-PARENT-CHILD');
            self::assertCount(1, $port->history($own)->messages);
            $this->denies(fn () => $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::PARENT, self::OTHER_CHILD]));
            $before = DB::table($this->outbox())->count();
            self::assertSame(1, $this->identity('revoke_parent_link', self::PARENT, ['link_id' => $class['link_id']])['changed']);
            $this->denies(fn () => $port->history($own));
            $this->denies(fn () => $port->send($own, self::PARENT, 'SYNTHETIC-PARENT-DENIED'));
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_real_approved_club_leadership_is_rechecked_after_revoke(): void
    {
        $this->nativeHost();
        $this->familyClass();
        $club = $this->schoolOwner('seed_club', extra: ['approved' => true, 'students' => [self::CHILD]]);
        $this->school(self::SCHOOL, function () use ($club): void {
            $this->policy('teacher', 'student', MessagePermission::Forbidden);
            $port = app(MessengerPort::class);
            self::assertTrue(app(ClubLeadership::class)->canLead(self::OWNER, $club['club_id']));
            self::assertTrue(app(ClubMembershipReader::class)->isActiveMember(self::CHILD, $club['club_id']));
            $channel = $port->createChannel(ChannelKind::Club, self::SCHOOL, [self::OWNER, self::CHILD], clubId: $club['club_id']);
            $port->send($channel, self::OWNER, 'SYNTHETIC-CLUB-CURRENT');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();
            self::assertSame(1, $this->schoolOwner('revoke_leadership', extra: ['club_staff_id' => $club['club_staff_id']])['changed']);
            self::assertFalse(app(ClubLeadership::class)->canLead(self::OWNER, $club['club_id']));
            $this->denies(fn () => $port->history($channel));
            $this->denies(fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-CLUB-DENIED'));
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_unverified_club_staff_and_pending_club_member_grant_no_channel(): void
    {
        $this->nativeHost();
        $this->familyClass();
        $unverified = $this->schoolOwner('seed_club', extra: ['approved' => false]);
        $pending = $this->schoolOwner('seed_club', extra: ['approved' => true, 'students' => [self::CHILD], 'active_member' => false]);
        $foreign = $this->schoolOwner('seed_club', school: self::OTHER_SCHOOL, extra: ['approved' => true]);
        $this->school(self::SCHOOL, function () use ($unverified, $pending, $foreign): void {
            $port = app(MessengerPort::class);
            self::assertFalse(app(ClubLeadership::class)->canLead(self::OWNER, $unverified['club_id']));
            self::assertFalse(app(ClubMembershipReader::class)->isActiveMember(self::CHILD, $pending['club_id']));
            $before = DB::table($this->outbox())->count();
            $this->denies(fn () => $port->createChannel(ChannelKind::Club, self::SCHOOL, [self::OWNER], clubId: $unverified['club_id']));
            $this->denies(fn () => $port->createChannel(ChannelKind::Club, self::SCHOOL, [self::OWNER, self::CHILD], clubId: $pending['club_id']));
            $this->denies(fn () => $port->createChannel(ChannelKind::Club, self::SCHOOL, [self::OWNER], clubId: $foreign['club_id']));
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_school_http_outage_after_success_refuses_warm_reads_and_writes(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->send($channel, self::OWNER, 'SYNTHETIC-SCHOOL-OUTAGE');
            self::assertCount(1, $port->history($channel)->messages);
            $before = DB::table($this->outbox())->count();
            $this->schoolOwners->stop();
            foreach ([fn () => $port->history($channel), fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-UNAVAILABLE-SCHOOL')] as $operation) {
                try {
                    $operation();
                    self::fail('Unavailable School granted a stale role');
                } catch (CapabilityUnavailable $error) {
                    self::assertNull($error->getPrevious());
                    self::assertStringNotContainsString('SYNTHETIC-UNAVAILABLE-SCHOOL', (string) $error);
                }
            }
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    private function familyClass(): array
    {
        $family = $this->identity('prepare_family', self::PARENT, ['student' => self::CHILD, 'other_student' => self::OTHER_CHILD]);

        return $this->schoolOwner('seed_class', extra: ['students' => [self::CHILD, self::OTHER_CHILD]]) + $family;
    }

    private function policy(string $actor, string $target, MessagePermission $permission): void
    {
        MessagePolicy::query()->updateOrCreate(['school_id' => self::SCHOOL, 'actor_role' => $actor, 'target_role' => $target], ['permission' => $permission]);
    }

    private function denies(Closure $operation): void
    {
        try {
            $operation();
            self::fail('Current host authority allowed a forbidden operation');
        } catch (AuthorizationException|ChatomException) {
            self::assertTrue(true);
        }
    }

    public function test_prescreen_wire_surface_matches_owner_contract(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-PRESCREEN-CONTRACT', clientMessageId: 'prescreen-contract');
            self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
        });
    }

    public function test_prescreen_rewrite_and_native_receipt_replay_survive_owner_restart(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $this->prescreenScenario('rewrite', 'SYNTHETIC-OWNER-REWRITE-A');
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $body = 'SYNTHETIC-ORIGINAL-PRESCREEN-REWRITE';
            $message = $port->send($channel, self::OWNER, $body, clientMessageId: 'prescreen-rewrite');
            self::assertSame('SYNTHETIC-OWNER-REWRITE-A', Message::query()->findOrFail($message->ref)->body);
            $first = $this->prescreenStats($body);
            self::assertSame(['allowed', 1, 0], [$first['verdict'], $first['verdicts'], $first['held']]);
            self::assertArrayNotHasKey('content_out', $first['status_view']);
            self::assertSame(1, $this->prescreenEffects());
            $this->moderationOwners->stop();
            $this->prescreenScenario('rewrite', 'SYNTHETIC-OWNER-REWRITE-B');
            $this->startModeration();
            self::assertSame($message->ref, $port->send($channel, self::OWNER, $body, clientMessageId: 'prescreen-rewrite')->ref);
            self::assertSame('SYNTHETIC-OWNER-REWRITE-A', Message::query()->findOrFail($message->ref)->body);
            self::assertSame(1, $this->prescreenEffects());
            self::assertSame($first['id'], $this->prescreenStats($body)['id']);
            self::assertCount(1, $port->history($channel)->messages);
        });
    }

    /** @return array<string, array{string}> */
    public static function prescreenUnavailableUpstreams(): array
    {
        return ['Commerce unavailable' => ['provider_unavailable'], 'Agent exception' => ['agent_exception']];
    }

    #[DataProvider('prescreenUnavailableUpstreams')]
    public function test_real_prescreen_keeps_unavailable_upstream_in_durable_human_custody(string $mode): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($mode): void {
            $this->prescreenScenario($mode);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $before = DB::table($this->outbox())->count();
            $body = 'SYNTHETIC-PRESCREEN-'.$mode;
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $port->send($channel, self::OWNER, $body, clientMessageId: 'prescreen-'.$mode);
                    self::fail('An unavailable upstream published content');
                } catch (MessageRejectedException) {
                    self::assertTrue(true);
                }
            }
            $stats = $this->prescreenStats($body);
            self::assertSame(['held', 1, 1, 'committed'], [$stats['verdict'], $stats['verdicts'], $stats['held'], $stats['preparation']]);
            self::assertFalse($stats['status_view']['complete']);
            self::assertTrue($stats['held_minor_surface']);
            self::assertSame(1, $stats['alerts']);
            self::assertSame($mode === 'provider_unavailable' ? 0 : 1, $this->prescreenEffects());
            self::assertSame([], $port->history($channel)->messages);
            self::assertSame($before, DB::table($this->outbox())->count());
            $log = file_get_contents(storage_path('owner-moderation.log'));
            self::assertStringNotContainsString($body, $log);
            self::assertStringNotContainsString('SYNTHETIC-UPSTREAM-ERROR-TEXT', $log);
        });
    }

    public function test_prescreen_http_outage_keeps_existing_history_and_refuses_new_publication(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-PRESCREEN-OUTAGE-BASELINE');
            $before = DB::table($this->outbox())->count();
            $this->moderationOwners->stop();

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-PRESCREEN-OUTAGE-DENIED');
                self::fail('An unavailable Moderation owner published content');
            } catch (CapabilityUnavailable $error) {
                self::assertNull($error->getPrevious());
                self::assertStringNotContainsString('SYNTHETIC-PRESCREEN-OUTAGE-DENIED', (string) $error);
            }
            self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
            self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
            self::assertSame($before, DB::table($this->outbox())->count());
        });
    }

    public function test_prescreen_owner_verdicts_remain_school_bound_for_identical_text_and_keys(): void
    {
        $this->nativeHost();
        $body = 'SYNTHETIC-PRESCREEN-SCHOOL-BOUND';
        $receipts = [];
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            $this->school($school, function () use ($school, $body, &$receipts): void {
                $port = app(MessengerPort::class);
                $channel = $port->createChannel(ChannelKind::Group, $school, [self::OWNER]);
                $message = $port->send($channel, self::OWNER, $body, clientMessageId: 'prescreen-school');
                $stats = $this->prescreenStats($body, $school);
                self::assertSame(1, $stats['verdicts']);
                self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
                $receipts[] = $stats['id'];
            });
        }
        self::assertCount(2, array_unique($receipts));
        self::assertSame(2, $this->prescreenEffects());
    }

    public function test_held_store_binds_prescreen_report_and_native_identity_without_duplicate_custody(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-HELD-IDENTITY', 'held-identity');
            self::assertSame(self::SCHOOL, $held->school_id);
            self::assertSame($this->prescreenStats($held->body)['id'], $held->prescreen_id);
            self::assertSame('held-identity', $held->client_message_id);
            $this->hold($port, $channel, 'SYNTHETIC-HELD-IDENTITY', 'held-identity');
            self::assertSame(1, HeldMessage::query()->where('chatom_channel_ref', $held->chatom_channel_ref)->count());
            self::assertSame(1, $this->prescreenEffects());
            self::assertSame(1, $this->prescreenStats($held->body, reportId: $held->report_id)['reports']);
            $this->expectException(ReceiptConflictException::class);
            $port->send($channel, self::OWNER, 'SYNTHETIC-CHANGED-HELD', clientMessageId: 'held-identity');
        });
    }

    public function test_authorized_held_release_publishes_the_stored_sender_and_replays_one_native_message(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->principal(self::PEER, self::SCHOOL);
            $held = $this->hold($port, $channel, 'SYNTHETIC-RELEASE-ORIGINAL', 'held-release', self::PEER);
            self::assertSame([], $port->history($channel)->messages);
            $this->principal(self::OWNER, self::SCHOOL);
            // Mutable input model is never trusted as the released content or sender.
            $held->body = 'SYNTHETIC-FORGED-MODEL';
            $held->sender_id = self::OWNER;
            $result = app(ReleaseHeldMessage::class)->execute($held);
            self::assertSame(HeldMessageStatus::Released, $result->status);
            self::assertSame(self::OWNER, $result->released_by);
            $message = Message::query()->findOrFail($result->released_message_ref);
            self::assertSame('SYNTHETIC-RELEASE-ORIGINAL', $message->body);
            self::assertSame(self::PEER, $message->sender_id);
            self::assertSame($result->released_message_ref, app(ReleaseHeldMessage::class)->execute($held)->released_message_ref);
            self::assertCount(1, $port->history($channel)->messages);
            self::assertSame('held', $this->prescreenStats('SYNTHETIC-RELEASE-ORIGINAL')['verdict']);
            self::assertSame(1, $this->prescreenEffects());
        });
    }

    public function test_held_without_a_client_key_gets_one_stable_native_release_identity(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $this->prescreenScenario('held');
            for ($attempt = 0; $attempt < 2; $attempt++) {
                try {
                    $port->send($channel, self::OWNER, 'SYNTHETIC-KEYLESS-HELD');
                    self::fail('Keyless held proposal published');
                } catch (MessageRejectedException) {
                    self::assertTrue(true);
                }
            }
            $held = HeldMessage::query()->where('chatom_channel_ref', $channel->ref)->sole();
            self::assertStringStartsWith('held:', $held->client_message_id);
            self::assertSame(69, strlen($held->client_message_id));
            $released = app(ReleaseHeldMessage::class)->execute($held);
            self::assertSame($released->released_message_ref, app(ReleaseHeldMessage::class)->execute($held)->released_message_ref);
            self::assertCount(1, $port->history($channel)->messages);
            self::assertSame(1, $this->prescreenEffects());
        });
    }

    public function test_held_binding_and_released_receipt_are_immutable_in_the_owning_sql_store(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-HELD-IMMUTABLE', 'held-immutable');

            try {
                HeldMessage::query()->whereKey($held->id)->update(['body' => 'SYNTHETIC-MUTATED-HELD']);
                self::fail('Bound held proposal changed');
            } catch (QueryException) {
                self::assertSame('SYNTHETIC-HELD-IMMUTABLE', $held->refresh()->body);
            }
            $released = app(ReleaseHeldMessage::class)->execute($held);

            try {
                HeldMessage::query()->whereKey($held->id)->update(['status' => HeldMessageStatus::Held->value, 'released_message_ref' => null]);
                self::fail('Released evidence reopened');
            } catch (QueryException) {
                self::assertSame(HeldMessageStatus::Released, $held->refresh()->status);
            }
            self::assertSame($released->released_message_ref, $port->history($channel)->messages[0]['ref']);
        });
    }

    public function test_held_release_denies_self_release_and_cross_school_identity(): void
    {
        $this->nativeHost();
        $held = $this->school(self::SCHOOL, function (): HeldMessage {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->principal(self::PEER, self::SCHOOL);
            $held = $this->hold($port, $channel, 'SYNTHETIC-RELEASE-DENIED', 'held-denied', self::PEER);
            $this->denies(fn () => app(ReleaseHeldMessage::class)->execute($held));
            self::assertSame(HeldMessageStatus::Held, $held->refresh()->status);
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());

            return $held;
        });
        $this->school(self::OTHER_SCHOOL, function () use ($held): void {
            try {
                app(ReleaseHeldMessage::class)->execute($held);
                self::fail('Cross-school held identity released');
            } catch (ModelNotFoundException) {
                self::assertSame(0, HeldMessage::query()->where('chatom_channel_ref', $held->chatom_channel_ref)->count());
            }
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
        });
    }

    /** @return array<string, array{string}> */
    public static function heldReleaseRevocations(): array
    {
        return ['reviewer identity' => ['identity'], 'reviewer school membership' => ['school'],
            'sender school membership' => ['sender'], 'sender native membership' => ['native_sender']];
    }

    #[DataProvider('heldReleaseRevocations')]
    public function test_held_release_rechecks_current_owner_authority(string $change): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($change): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->principal(self::PEER, self::SCHOOL);
            $held = $this->hold($port, $channel, 'SYNTHETIC-RELEASE-REVOKED', 'held-revoke', self::PEER);
            $this->principal(self::OWNER, self::SCHOOL);

            if ($change === 'identity') {
                $this->identity('credential_revoke', self::OWNER, ['credential_id' => $this->credentials[self::OWNER]['credential_id']]);
            } elseif ($change === 'native_sender') {
                $port->removeMember($channel, self::PEER);
            } else {
                $this->schoolOwner('revoke_staff', $change === 'sender' ? self::PEER : self::OWNER);
            }
            $this->denies(fn () => app(ReleaseHeldMessage::class)->execute($held));
            self::assertSame(HeldMessageStatus::Held, $held->refresh()->status);
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
        });
    }

    public function test_blocked_held_content_cannot_be_released_by_a_channel_owner(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-BLOCKED-RELEASE', 'held-blocked', mode: 'rejected');
            $this->denies(fn () => app(ReleaseHeldMessage::class)->execute($held));
            self::assertSame(HeldMessageStatus::Blocked, $held->refresh()->status);
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
        });
    }

    public function test_held_release_rolls_back_native_effect_when_local_release_record_fails_then_retries(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-RELEASE-ROLLBACK', 'held-rollback');
            $before = DB::table($this->outbox())->count();
            HeldMessage::updated(static function (HeldMessage $row): void {
                if ($row->status === HeldMessageStatus::Released) {
                    throw new RuntimeException('SYNTHETIC-RELEASE-RECORD-FAULT');
                }
            });

            try {
                app(ReleaseHeldMessage::class)->execute($held);
                self::fail('Expected local release persistence failure');
            } catch (RuntimeException $error) {
                self::assertSame('SYNTHETIC-RELEASE-RECORD-FAULT', $error->getMessage());
            } finally {
                HeldMessage::flushEventListeners();
                HeldMessage::bootBelongsToTenant();
            }
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame(HeldMessageStatus::Held, $held->refresh()->status);
            $result = app(ReleaseHeldMessage::class)->execute($held);
            self::assertSame($result->released_message_ref, $port->history($channel)->messages[0]['ref']);
            self::assertSame(1, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
        });
    }

    /** @return array<string, array{string}> */
    public static function heldPrescreenChanges(): array
    {
        return ['owner outage' => ['outage'], 'owner verdict revoked' => ['revoke']];
    }

    #[DataProvider('heldPrescreenChanges')]
    public function test_held_release_requires_current_prescreen_custody(string $change): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($change): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-HELD-CURRENT-'.$change, 'held-current');

            if ($change === 'outage') {
                $this->moderationOwners->stop();
            } else {
                $this->moderationOwners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/chatom-transcript-prescreen.php',
                    ['school' => self::SCHOOL, 'content_hash' => hash('sha256', $held->body), 'action' => 'revoke']);
            }

            try {
                app(ReleaseHeldMessage::class)->execute($held);
                self::fail('Release used stale/unavailable prescreen custody');
            } catch (CapabilityUnavailable $error) {
                self::assertNull($error->getPrevious());
            }
            self::assertSame(HeldMessageStatus::Held, $held->refresh()->status);
            self::assertSame(0, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
        });
    }

    public function test_held_release_commit_survives_process_death_before_ack_and_a_new_worker_replays(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-RELEASE-CRASH', 'held-crash');
            $first = $this->releaseWorker($held, true);
            self::assertSame(73, $first->getExitCode(), $first->getErrorOutput().$first->getOutput());
            self::assertSame(HeldMessageStatus::Released, $held->refresh()->status);
            $original = $held->released_message_ref;
            $this->moderationOwners->stop();
            $this->prescreenScenario('published');
            $this->startModeration();
            $second = $this->releaseWorker($held, false);
            self::assertSame(0, $second->getExitCode(), $second->getErrorOutput().$second->getOutput());
            $receipt = json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['released', $original, 'community_runtime'], [$receipt['status'], $receipt['message'], $receipt['login']]);
            self::assertNotSame(DB::selectOne('SELECT pg_backend_pid() AS pid')->pid, $receipt['backend']);
            self::assertSame(1, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
            self::assertSame($original, $port->history($channel)->messages[0]['ref']);
            self::assertSame(1, $this->prescreenEffects());
            self::assertSame('held', $this->prescreenStats('SYNTHETIC-RELEASE-CRASH')['verdict']);
        });
    }

    public function test_held_release_realtime_retry_preserves_one_canonical_publication(): void
    {
        $this->nativeHost(broadcast: true);
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $held = $this->hold($port, $channel, 'SYNTHETIC-HELD-TRANSPORT', 'held-transport');
            $transport = app(CandidateBroadcast::class);
            $transport->unavailable = true;
            $released = app(ReleaseHeldMessage::class)->execute($held);
            $message = $released->released_message_ref;
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]), Artisan::output());
            self::assertGreaterThan(0, $transport->attempts);
            self::assertSame($message, $port->history($channel)->messages[0]['ref']);
            $table = app(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
            $transport->unavailable = false;
            DB::table($table)->where('consumer_key', 'core.broadcast')->where('status', 'pending')->update(['available_at' => now()->subSecond()]);
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]), Artisan::output());
            self::assertSame($message, app(ReleaseHeldMessage::class)->execute($held)->released_message_ref);
            self::assertSame(1, Message::query()->where('channel_id', $held->chatom_channel_ref)->count());
            self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$message)->count());
            self::assertStringContainsString($message, implode("\n", $transport->delivered));
        });
    }

    private function hold(MessengerPort $port, MessengerChannelRef $channel, string $body,
        string $key, string $sender = self::OWNER, string $mode = 'held'): HeldMessage
    {
        $this->prescreenScenario($mode);

        try {
            $port->send($channel, $sender, $body, clientMessageId: $key);
            self::fail('Held proposal was published');
        } catch (MessageRejectedException) {
            self::assertTrue(true);
        }

        return HeldMessage::query()->where('chatom_channel_ref', $channel->ref)->where('client_message_id', $key)->firstOrFail();
    }

    private function releaseWorker(HeldMessage $held, bool $crash): Process
    {
        $script = dirname(__DIR__).'/Fixtures/held-release-worker.php';
        $process = new Process([PHP_BINARY, $script, json_encode(['held' => $held->id, 'school' => self::SCHOOL,
            'credential' => $this->credentials[self::OWNER]['actor_credential'], 'crash_after_commit' => $crash], JSON_THROW_ON_ERROR)],
            dirname(base_path(), 2), array_replace(getenv(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username')]));
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    public function test_messenger_event_is_atomic_ref_only_and_replays_the_same_native_identity(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            self::assertInstanceOf(LocalEventBus::class, app(EventBus::class));
            self::assertInstanceOf(LocalEventRegistry::class, app(EventRegistry::class));
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-PRIVATE-TEXT', clientMessageId: 'event-replay');
            $row = $this->messengerEvent($message->ref);
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab]/', $row->id);
            self::assertSame(['school', self::SCHOOL, 'user', self::OWNER],
                [$row->origin_scope_type, $row->origin_scope_id, $row->actor_type, $row->actor_id]);
            self::assertEquals(['channel_ref' => $channel->ref, 'message_ref' => $message->ref, 'sender_id' => self::OWNER],
                json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('SYNTHETIC-EVENT-PRIVATE-TEXT', $row->payload);
            self::assertNull($row->relayed_at);
            $record = $this->nativeMessageEvent($message->ref);
            self::assertTrue(DB::transaction(fn (): bool => app(NativeMessengerEvents::class)->consume(
                app(SpaceDefinitions::class)->get(SpaceId::from('default')), $record)));
            self::assertSame($message->ref, $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-PRIVATE-TEXT', clientMessageId: 'event-replay')->ref);
            self::assertSame($row->id, $this->messengerEvent($message->ref)->id);
        });
    }

    public function test_messenger_event_sql_failure_rolls_back_native_publication_then_retries(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $before = DB::table($this->outbox())->count();
            $ownerBefore = DB::table('carrier_outbox')->where('name', 'messenger.message.sent')->count();
            DB::select("SELECT set_config('candidate.messenger_event_fault','on',false)");

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-ROLLBACK', clientMessageId: 'event-rollback');
                self::fail('Owning event failure did not abort native publication');
            } catch (RuntimeException $error) {
                self::assertSame('MESSENGER_SEND_UNKNOWN', $error->getMessage());
                self::assertNull($error->getPrevious());
            } finally {
                DB::select("SELECT set_config('candidate.messenger_event_fault','off',false)");
            }
            self::assertSame(0, Message::query()->where('channel_id', $channel->ref)->count());
            self::assertSame($before, DB::table($this->outbox())->count());
            self::assertSame($ownerBefore, DB::table('carrier_outbox')->where('name', 'messenger.message.sent')->count());
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-ROLLBACK', clientMessageId: 'event-rollback');
            self::assertSame($message->ref, $port->history($channel)->messages[0]['ref']);
            self::assertNotNull($this->messengerEvent($message->ref));
        });
    }

    public function test_messenger_event_refuses_changed_fact_and_cross_school_replay(): void
    {
        $this->nativeHost();
        $record = $this->school(self::SCHOOL, function (): OutboxRecord {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-CONFLICT');
            $record = $this->nativeMessageEvent($message->ref);
            foreach (['__time' => '2026-01-01T00:00:00Z', 'sender' => ['type' => 'account', 'id' => self::PEER]] as $key => $value) {
                $payload = $record->payload;
                $payload[$key] = $value;

                try {
                    DB::transaction(fn (): bool => app(NativeMessengerEvents::class)->consume(
                        app(SpaceDefinitions::class)->get(SpaceId::from('default')),
                        new OutboxRecord($record->eventId, $record->event, $payload, $record->topic)));
                    self::fail('Changed native fact accepted by owning event bridge');
                } catch (RuntimeException $error) {
                    self::assertContains($error->getMessage(), ['MESSENGER_EVENT_CONFLICT', 'MESSENGER_EVENT_SOURCE_MISMATCH']);
                }
            }
            $this->messengerEvent($message->ref);

            return $record;
        });
        $this->school(self::OTHER_SCHOOL, function () use ($record): void {
            self::assertFalse(DB::transaction(fn (): bool => app(NativeMessengerEvents::class)->consume(
                app(SpaceDefinitions::class)->get(SpaceId::from('default')), $record)));
        });
    }

    public function test_messenger_event_waits_for_held_release_and_keeps_the_original_sender(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $before = DB::table('carrier_outbox')->where('name', 'messenger.message.sent')->count();
            $this->principal(self::PEER, self::SCHOOL);
            $held = $this->hold($port, $channel, 'SYNTHETIC-HELD-EVENT', 'held-event', self::PEER);
            self::assertSame($before, DB::table('carrier_outbox')->where('name', 'messenger.message.sent')->count());
            $this->principal(self::OWNER, self::SCHOOL);
            $released = app(ReleaseHeldMessage::class)->execute($held);
            $row = $this->messengerEvent($released->released_message_ref);
            self::assertSame(self::PEER, $row->actor_id);
            self::assertSame(self::PEER, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['sender_id']);
            self::assertSame($released->released_message_ref, app(ReleaseHeldMessage::class)->execute($held)->released_message_ref);
            self::assertSame($row->id, $this->messengerEvent($released->released_message_ref)->id);
        });
    }

    public function test_messenger_event_owner_relay_retries_actual_transport_permission_denial(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-TRANSPORT');
            $row = $this->messengerEvent($message->ref);
            // Read/mutate only this run's transport catalog through its canonical fixture administrator.
            $admin = DB::connection('fixture_admin');
            $alias = $admin->table('integration.principal_aliases')->where('alias', 'messenger')->first();
            self::assertNotNull($alias);
            $admin->table('integration.principal_aliases')->where('alias', 'messenger')->delete();

            try {
                app(Relay::class)->publishPending();
                self::fail('Transport publication bypassed producer authority');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->errorInfo[0]);
            } finally {
                $admin->table('integration.principal_aliases')->insert((array) $alias);
            }
            self::assertNull($this->messengerEvent($message->ref)->relayed_at);
            self::assertSame(0, $admin->table('integration.publications')->where('event_id', $row->id)->count());
            // The owner relay publishes at most 100 rows per page; other profile scenarios share this run DB.
            $remaining = DB::table('carrier_outbox')->whereNull('relayed_at')->count();
            $published = 0;
            for ($page = 0; $page <= intdiv($remaining, 100) && $this->messengerEvent($message->ref)->relayed_at === null; $page++) {
                $published += app(Relay::class)->publishPending();
            }
            self::assertGreaterThan(0, $published);
            self::assertNotNull($this->messengerEvent($message->ref)->relayed_at);
            self::assertSame(1, $admin->table('integration.publications')->where('event_id', $row->id)->count());
            self::assertSame([], OwnerRuntimeFixture::deliveries($row->id));
        });
    }

    public function test_messenger_event_publication_survives_worker_exit_before_ack_and_replays_without_a_consumer_claim(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $message = $port->send($channel, self::OWNER, 'SYNTHETIC-EVENT-RESTART');
            $row = $this->messengerEvent($message->ref);
            $first = $this->eventPublicationWorker(true);
            self::assertSame(74, $first->getExitCode(), $first->getErrorOutput().$first->getOutput());
            self::assertNotNull($this->messengerEvent($message->ref)->relayed_at);
            $second = $this->eventPublicationWorker(false);
            self::assertSame(0, $second->getExitCode(), $second->getErrorOutput().$second->getOutput());
            $receipt = json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(0, $receipt['published']);
            self::assertSame('community_runtime', $receipt['login']);
            $publication = DB::connection('fixture_admin')->table('integration.publications')->where('event_id', $row->id)->sole();
            self::assertSame(['messenger', 'messenger.message.sent', 'community_runtime', self::SCHOOL],
                [$publication->producer, $publication->name, $publication->publisher_role, $publication->school_id]);
            self::assertEquals(json_decode($row->payload, true), json_decode($publication->payload, true));
            self::assertSame([], OwnerRuntimeFixture::catalogRecipients('messenger', 'messenger.message.sent', 1));
            self::assertSame([], OwnerRuntimeFixture::deliveries($row->id));
            self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $row->id)->count());
        });
    }

    public function test_channel_publisher_captures_metadata_and_every_bootstrap_member_in_the_native_transaction(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole();
            self::assertSame(self::OWNER, $meta->provisioned_by);
            $created = $this->owningChannelEvent('messenger.channel.created', $channel->ref);
            self::assertEquals(['channel_ref' => $channel->ref, 'kind' => 'group'], json_decode($created->payload, true));
            self::assertSame(self::OWNER, $created->actor_id);
            self::assertSame(2, DB::table('carrier_outbox')->where('name', 'messenger.member.added')->where('payload->channel_ref', $channel->ref)->count());
            foreach ([self::OWNER, self::PEER] as $user) {
                $member = $this->owningChannelEvent('messenger.member.added', $channel->ref, $user);
                self::assertEquals(['channel_ref' => $channel->ref, 'user_id' => $user], json_decode($member->payload, true));
                self::assertSame(self::OWNER, $member->actor_id);
            }
            $rows = DB::table($this->outbox())->where('topic', $channel->ref)->whereIn('event', ['channel.created', 'member.added'])->get();
            self::assertCount(3, $rows);
            $ids = DB::table('carrier_outbox')->where('payload->channel_ref', $channel->ref)->pluck('id')->all();
            foreach ($rows as $row) {
                self::assertSame('fanned', $row->status);
                $record = new OutboxRecord($row->event_id, $row->event, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), $row->topic);
                self::assertTrue($this->replayNative($record));
            }
            self::assertEqualsCanonicalizing($ids, DB::table('carrier_outbox')->where('payload->channel_ref', $channel->ref)->pluck('id')->all());
            foreach ($ids as $id) {
                $row = DB::table('carrier_outbox')->where('id', $id)->sole();
                self::assertMatchesRegularExpression('/^[0-9a-f-]{14}7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id);
                self::assertSame(['school', self::SCHOOL, 'user', 1, 'messenger'],
                    [$row->origin_scope_type, $row->origin_scope_id, $row->actor_type, $row->schema_version, $row->owner_module]);
                self::assertNull($row->relayed_at);
                self::assertStringNotContainsString('body', $row->payload);
            }
        });
    }

    public function test_member_publisher_distinguishes_initiator_target_noop_and_a_new_membership_transition(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->addMember($channel, self::PEER);
            $first = $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER);
            self::assertSame(self::OWNER, $first->actor_id);
            self::assertEquals(['channel_ref' => $channel->ref, 'user_id' => self::PEER], json_decode($first->payload, true));
            $record = $this->nativeChannelEvent('member.added', $channel->ref, self::PEER);
            self::assertTrue($this->replayNative($record));
            $nativeBefore = DB::table($this->outbox())->where('event', 'member.added')->where('topic', $channel->ref)->count();
            $port->addMember($channel, self::PEER);
            self::assertSame($first->id, $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER)->id);
            self::assertSame($nativeBefore, DB::table($this->outbox())->where('event', 'member.added')->where('topic', $channel->ref)->count());
            $port->removeMember($channel, self::PEER);
            $port->addMember($channel, self::PEER);
            $rows = DB::table('carrier_outbox')->where('name', 'messenger.member.added')->where('payload->channel_ref', $channel->ref)->where('payload->user_id', self::PEER)->get();
            self::assertCount(2, $rows);
            self::assertCount(2, array_unique($rows->pluck('id')->all()));
            self::assertSame($nativeBefore + 1, DB::table($this->outbox())->where('event', 'member.added')->where('topic', $channel->ref)->count());
        });
    }

    public function test_member_admission_allows_current_add_noop_and_readmission_with_distinct_facts(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->addMember($channel, self::PEER);
            $first = $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER);
            $before = $this->admissionState();
            $port->addMember($channel, self::PEER);
            self::assertSame($before, $this->admissionState());
            $port->removeMember($channel, self::PEER);
            self::assertNull($this->nativeMember($channel, self::PEER));
            $port->addMember($channel, self::PEER);
            self::assertNotNull($this->nativeMember($channel, self::PEER));
            $events = DB::table('carrier_outbox')->where('name', 'messenger.member.added')
                ->where('payload->channel_ref', $channel->ref)->where('payload->user_id', self::PEER)->get();
            self::assertCount(2, $events);
            self::assertCount(2, array_unique($events->pluck('id')->all()));
            self::assertContains($first->id, $events->pluck('id')->all());
            foreach ($events as $event) {
                self::assertSame(self::OWNER, $event->actor_id);
            }
        });
    }

    public static function admissionRevocations(): array
    {
        $cases = [];
        foreach (['actor_school', 'target_school', 'actor_credential', 'actor_account', 'target_block', 'target_erase'] as $revoke) {
            foreach (['absent', 'present', 'removed'] as $state) {
                $cases[$revoke.'_'.$state] = [$revoke, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('admissionRevocations')]
    public function test_member_admission_rechecks_current_authority_before_add_noop_and_readmission(string $revoke, string $state): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($revoke, $state): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            // Warm the same actual port and owner readers before changing the owner state.
            $port->addMember($channel, self::PEER);
            self::assertNotNull($this->nativeMember($channel, self::PEER));
            $port->history($channel);

            if ($state !== 'present') {
                $port->removeMember($channel, self::PEER);
            }

            if ($state === 'absent') {
                $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            }
            match ($revoke) {
                'actor_school' => $this->schoolOwner('revoke_staff'),
                'target_school' => $this->schoolOwner('revoke_staff', self::PEER),
                'actor_credential' => $this->identity('credential_revoke', extra: $this->credentials[self::OWNER]),
                'actor_account' => $this->identity('account_block'),
                'target_block' => $this->identity('account_block', self::PEER),
                'target_erase' => $this->identity('account_erase', self::PEER),
            };
            // Native owner authority survives these remote revocations.
            app(Authorizer::class)->authorize(ActorRef::of('account', self::OWNER),
                ChannelAction::AddMembers, ChannelId::from($channel->ref), SpaceId::from('default'));
            $before = $this->admissionState();

            try {
                try {
                    $port->addMember($channel, self::PEER);
                    self::fail('Revoked host authority admitted a member or accepted a duplicate');
                } catch (AuthorizationException $error) {
                    self::assertStringStartsWith('MESSENGER_', $error->getMessage());
                }
                self::assertSame($before, $this->admissionState());
                self::assertSame($state === 'present', $this->nativeMember($channel, self::PEER) !== null);
            } finally {
                match ($revoke) {
                    'actor_school' => $this->schoolOwner('seed_staff'),
                    'target_school' => $this->schoolOwner('seed_staff', self::PEER),
                    'actor_credential' => $this->credentials[self::OWNER] = $this->identity('issue'),
                    'actor_account' => $this->identity('restore_account'),
                    'target_block', 'target_erase' => $this->identity('restore_account', self::PEER),
                };
                $this->principal(self::OWNER, self::SCHOOL);
            }
            $port->addMember($channel, self::PEER);
            self::assertNotNull($this->nativeMember($channel, self::PEER));

            if ($state === 'present') {
                self::assertSame($before, $this->admissionState());
            } else {
                self::assertNotSame($before, $this->admissionState());
            }
        });
    }

    public function test_member_admission_denies_foreign_school_and_target_with_only_foreign_membership(): void
    {
        $this->nativeHost();
        $channel = $this->school(self::SCHOOL, fn () => app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]));
        $this->school(self::OTHER_SCHOOL, function () use ($channel): void {
            $before = $this->admissionState();

            try {
                app(MessengerPort::class)->addMember($channel, self::PEER);
                self::fail('Foreign school admitted a member');
            } catch (AuthorizationException) {
                self::assertSame($before, $this->admissionState());
            }
        });
        $this->school(self::SCHOOL, function () use ($channel): void {
            $this->schoolOwner('revoke_staff', self::PEER);
            $before = $this->admissionState();

            try {
                app(MessengerPort::class)->addMember($channel, self::PEER);
                self::fail('Foreign-only target admitted a member');
            } catch (AuthorizationException) {
                self::assertSame($before, $this->admissionState());
            } finally {
                $this->schoolOwner('seed_staff', self::PEER);
            }
        });
    }

    public function test_member_admission_requires_native_permission_in_addition_to_current_host_policy(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->schoolOwner('seed_staff', self::PARENT);
            $this->principal(self::PEER, self::SCHOOL);
            $before = $this->admissionState();

            try {
                $port->addMember($channel, self::PARENT);
                self::fail('Native member without AddMember permission admitted a target');
            } catch (ChatomException) {
                self::assertSame($before, $this->admissionState());
            } finally {
                $this->schoolOwner('revoke_staff', self::PARENT);
            }
        });
    }

    public function test_member_admission_rechecks_connection_policy_after_removal(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $port->removeMember($channel, self::PEER);
            $policy = MessagePolicy::query()->where('actor_role', 'teacher')->where('target_role', 'teacher')->sole();
            $old = $policy->permission;
            $policy->update(['permission' => MessagePermission::Forbidden]);
            $before = $this->admissionState();

            try {
                $port->addMember($channel, self::PEER);
                self::fail('Revoked connection policy allowed re-admission');
            } catch (AuthorizationException) {
                self::assertSame($before, $this->admissionState());
            } finally {
                $policy->update(['permission' => $old]);
            }
            $port->addMember($channel, self::PEER);
            self::assertNotNull($this->nativeMember($channel, self::PEER));
        });
    }

    public static function admissionOwnerOutages(): array
    {
        return [['identity'], ['school']];
    }

    #[DataProvider('admissionOwnerOutages')]
    public function test_member_admission_refuses_owner_http_outage_on_a_warm_port(string $owner): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($owner): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $port->removeMember($channel, self::PEER);
            match ($owner) {
                'identity' => $this->owners->stop(),
                'school' => $this->schoolOwners->stop(),
            };
            $before = $this->admissionState();

            try {
                $port->addMember($channel, self::PEER);
                self::fail('Unavailable owner admitted a member');
            } catch (CapabilityUnavailable) {
                self::assertSame($before, $this->admissionState());
            }
        });
    }

    private function nativeMember(MessengerChannelRef $channel, string $user): mixed
    {
        return app(Members::class)->find(new FindMember(ChannelId::from($channel->ref), ActorRef::of('account', $user), SpaceId::from('default')));
    }

    private function admissionState(): array
    {
        $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
        $result = [];
        foreach ([$space->table('channels'), $space->table('members'), $space->table('outbox'), $space->table('outbox_deliveries'), 'carrier_outbox', 'carrier_inbox'] as $table) {
            $rows = DB::table($table)->get()->map(static fn ($row): string => json_encode($row, JSON_THROW_ON_ERROR))->all();
            sort($rows, SORT_STRING);
            $result[$table] = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
        }
        // Keep the real scoped metadata SQL guard active.
        $result['metadata'] = hash('sha256', ChannelMeta::query()->orderBy('id')->get()->toJson());

        return $result;
    }

    public static function classAdmissionAges(): array
    {
        return [['minor'], ['adult']];
    }

    #[DataProvider('classAdmissionAges')]
    public function test_class_member_admission_allows_current_add_noop_and_new_readmission_fact(string $age): void
    {
        $class = $this->classAdmissionHost($age);
        $this->school(self::SCHOOL, function () use ($class): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER], classId: $class['class_id']);
            $port->addMember($channel, self::CHILD);
            $first = $this->owningChannelEvent('messenger.member.added', $channel->ref, self::CHILD);
            $before = $this->admissionState();
            $port->addMember($channel, self::CHILD);
            self::assertSame($before, $this->admissionState());
            $port->removeMember($channel, self::CHILD);
            $port->addMember($channel, self::CHILD);
            $events = DB::table('carrier_outbox')->where('name', 'messenger.member.added')
                ->where('payload->channel_ref', $channel->ref)->where('payload->user_id', self::CHILD)->get();
            self::assertCount(2, $events);
            self::assertCount(2, array_unique($events->pluck('id')->all()));
            self::assertContains($first->id, $events->pluck('id')->all());
            foreach ($events as $event) {
                self::assertSame(self::OWNER, $event->actor_id);
            }
            self::assertNotNull($this->nativeMember($channel, self::CHILD));
        });
    }

    public static function classAdmissionRevocations(): array
    {
        $cases = [];
        foreach (['minor', 'adult'] as $age) {
            foreach (['teaching', 'enrollment', 'class_inactive'] as $revoke) {
                foreach (['absent', 'present', 'removed'] as $state) {
                    $cases[$age.'_'.$revoke.'_'.$state] = [$age, $revoke, $state];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('classAdmissionRevocations')]
    public function test_class_member_admission_rechecks_teaching_enrollment_and_active_class(string $age, string $revoke, string $state): void
    {
        $class = $this->classAdmissionHost($age);
        $this->school(self::SCHOOL, function () use ($class, $revoke, $state): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER], classId: $class['class_id']);
            $port->addMember($channel, self::CHILD);

            if ($state !== 'present') {
                $port->removeMember($channel, self::CHILD);
            }

            if ($state === 'absent') {
                $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER], classId: $class['class_id']);
            }
            $changed = match ($revoke) {
                'teaching' => $this->schoolOwner('revoke_teaching', extra: ['subject_id' => $class['subject_id']]),
                'enrollment' => $this->schoolOwner('revoke_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => false]),
            };
            self::assertTrue((bool) $changed['changed']);
            // School membership and native ownership survive the revoked class fact.
            self::assertTrue(app(SchoolMembershipReader::class)->inSchool(self::CHILD, self::SCHOOL)->student);
            self::assertContains('teacher', app(SchoolMembershipReader::class)->inSchool(self::OWNER, self::SCHOOL)->positions);
            match ($revoke) {
                'teaching' => self::assertFalse(app(ClassTeachingReader::class)->teaches(self::OWNER, $class['class_id'], self::SCHOOL)),
                'enrollment' => self::assertFalse(app(JournalStudentReader::class)->enrolled(self::CHILD, now()->toDateString(), self::SCHOOL, $class['class_id'])),
                'class_inactive' => self::assertFalse(app(SchoolClassReader::class)->get($class['class_id'], self::SCHOOL)->isActive),
            };
            app(Authorizer::class)->authorize(ActorRef::of('account', self::OWNER), ChannelAction::AddMembers,
                ChannelId::from($channel->ref), SpaceId::from('default'));
            $before = $this->admissionState();

            try {
                try {
                    $port->addMember($channel, self::CHILD);
                    self::fail('Revoked class fact allowed add/noop/re-admission');
                } catch (AuthorizationException $error) {
                    self::assertStringStartsWith('MESSENGER_', $error->getMessage());
                }
                self::assertSame($before, $this->admissionState());
                self::assertSame($state === 'present', $this->nativeMember($channel, self::CHILD) !== null);
            } finally {
                $restored = match ($revoke) {
                    'teaching' => $this->schoolOwner('restore_teaching', extra: ['subject_id' => $class['subject_id'], 'class_id' => $class['class_id']]),
                    'enrollment' => $this->schoolOwner('restore_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                    'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => true]),
                };

                if ($revoke === 'enrollment') {
                    // Restoration is a new synthetic episode, never reopening the closed one.
                    self::assertNotSame($changed['closed_enrollment_id'], $restored['enrollment_id']);
                }
            }
            $port->addMember($channel, self::CHILD);
            self::assertNotNull($this->nativeMember($channel, self::CHILD));

            if ($state === 'present') {
                self::assertSame($before, $this->admissionState());
            } else {
                self::assertNotSame($before, $this->admissionState());
            }
        });
    }

    #[DataProvider('classAdmissionAges')]
    public function test_class_member_admission_denies_student_from_another_class_and_foreign_school(string $age): void
    {
        $this->classAdmissionHost($age);
        // A second real class is taught by the same actor; target stays in the first class.
        $other = $this->schoolOwner('seed_class');
        $channel = $this->school(self::SCHOOL, function () use ($other): MessengerChannelRef {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER], classId: $other['class_id']);
            self::assertFalse(app(JournalStudentReader::class)->enrolled(self::CHILD, now()->toDateString(), self::SCHOOL, $other['class_id']));
            $before = $this->admissionState();

            try {
                $port->addMember($channel, self::CHILD);
                self::fail('A different class supplied class-channel admission');
            } catch (AuthorizationException) {
                self::assertSame($before, $this->admissionState());
            }

            return $channel;
        });
        $this->school(self::OTHER_SCHOOL, function () use ($channel): void {
            $before = $this->admissionState();

            try {
                app(MessengerPort::class)->addMember($channel, self::CHILD);
                self::fail('Foreign school supplied class-channel admission');
            } catch (AuthorizationException) {
                self::assertSame($before, $this->admissionState());
            }
        });
    }

    #[DataProvider('admissionOwnerOutages')]
    public function test_class_member_admission_refuses_actual_owner_outage_after_removal(string $owner): void
    {
        $class = $this->classAdmissionHost('minor');
        $this->school(self::SCHOOL, function () use ($class, $owner): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER, self::CHILD], classId: $class['class_id']);
            $port->removeMember($channel, self::CHILD);
            match ($owner) {
                'identity' => $this->owners->stop(),
                'school' => $this->schoolOwners->stop(),
            };
            $before = $this->admissionState();

            try {
                $port->addMember($channel, self::CHILD);
                self::fail('Owner outage allowed class re-admission');
            } catch (CapabilityUnavailable) {
                self::assertSame($before, $this->admissionState());
            }
        });
    }

    public function test_class_member_admission_preserves_native_owner_event_rollback_then_retries(): void
    {
        $class = $this->classAdmissionHost('minor');
        $this->school(self::SCHOOL, function () use ($class): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER], classId: $class['class_id']);
            $before = $this->admissionState();
            DB::select("SELECT set_config('candidate.messenger_event_fault','messenger.member.added',false)");

            try {
                $port->addMember($channel, self::CHILD);
                self::fail('Owner event failure did not roll back class admission');
            } catch (QueryException $error) {
                self::assertSame('P0001', $error->errorInfo[0]);
            } finally {
                DB::select("SELECT set_config('candidate.messenger_event_fault','off',false)");
            }
            self::assertSame($before, $this->admissionState());
            self::assertNull($this->nativeMember($channel, self::CHILD));
            $port->addMember($channel, self::CHILD);
            self::assertNotNull($this->nativeMember($channel, self::CHILD));
            $this->owningChannelEvent('messenger.member.added', $channel->ref, self::CHILD);
        });
    }

    public static function bootstrapClassFacts(): array
    {
        $cases = [];
        foreach (['minor', 'adult'] as $age) {
            foreach (['current', 'enrollment', 'teaching', 'class_inactive', 'other_class'] as $fact) {
                $cases[$age.'_'.$fact] = [$age, $fact];
            }
        }

        return $cases;
    }

    #[DataProvider('bootstrapClassFacts')]
    public function test_bootstrap_class_roster_requires_current_class_authority(string $age, string $fact): void
    {
        $class = $this->classAdmissionHost($age);
        $this->school(self::SCHOOL, function () use ($class, $fact): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER, self::CHILD], classId: $class['class_id']);
            $targetClass = $class['class_id'];

            if ($fact === 'other_class') {
                $targetClass = $this->schoolOwner('seed_class')['class_id'];
            } elseif ($fact !== 'current') {
                match ($fact) {
                    'teaching' => $this->schoolOwner('revoke_teaching', extra: ['subject_id' => $class['subject_id']]),
                    'enrollment' => $this->schoolOwner('revoke_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                    'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => false]),
                };
            }
            $before = $this->admissionState();

            try {
                if ($fact === 'current') {
                    $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER, self::CHILD], classId: $targetClass);
                    self::assertNotNull($this->nativeMember($channel, self::CHILD));
                    $this->owningChannelEvent('messenger.member.added', $channel->ref, self::CHILD);
                } else {
                    $this->denies(fn () => $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL,
                        [self::OWNER, self::CHILD], classId: $targetClass));
                    self::assertSame($before, $this->admissionState());
                }
            } finally {
                match ($fact) {
                    'teaching' => $this->schoolOwner('restore_teaching', extra: ['subject_id' => $class['subject_id'], 'class_id' => $class['class_id']]),
                    'enrollment' => $this->schoolOwner('restore_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                    'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => true]),
                    default => null,
                };
            }
        });
    }

    public static function bootstrapTargetChanges(): array
    {
        return [['group', 'account_block'], ['group', 'account_erase'], ['direct', 'account_block'], ['direct', 'account_erase']];
    }

    #[DataProvider('bootstrapTargetChanges')]
    public function test_bootstrap_roster_rechecks_target_identity_before_any_native_effect(string $kind, string $change): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($kind, $change): void {
            $port = app(MessengerPort::class);
            // Warm both the owner readers and, for direct, its existing pair mapping.
            $port->createChannel(ChannelKind::from($kind), self::SCHOOL, [self::OWNER, self::PEER]);
            $this->identity($change, self::PEER);
            $before = $this->admissionState();

            try {
                $this->denies(fn () => $port->createChannel(ChannelKind::from($kind), self::SCHOOL, [self::OWNER, self::PEER]));
                self::assertSame($before, $this->admissionState());
            } finally {
                $this->identity('restore_account', self::PEER);
            }
        });
    }

    public function test_real_owner_text_journey_bootstrap_admission_release_revoke_and_recovery(): void
    {
        $this->nativeHost(broadcast: true);
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $port->addMember($channel, self::PEER, role: 'moderator');
            $port->addMember($channel, self::PEER, role: 'moderator');
            $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER);
            $logs = [];
            Log::listen(static function (MessageLogged $event) use (&$logs): void {
                $logs[] = $event->message.json_encode($event->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
            });
            $transport = app(CandidateBroadcast::class);
            $transport->unavailable = true;
            $first = $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-FIRST', clientMessageId: 'journey-first');
            self::assertSame($first->ref, $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-FIRST', clientMessageId: 'journey-first')->ref);

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-CHANGED', clientMessageId: 'journey-first');
                self::fail('Changed strict key was accepted');
            } catch (ReceiptConflictException) {
                self::assertCount(1, $port->history($channel)->messages);
            }
            $second = $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-SECOND', clientMessageId: 'journey-second');
            $page = $port->history($channel, limit: 1);
            self::assertNotNull($page->nextCursor);
            $third = $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-THIRD', clientMessageId: 'journey-third');
            $rest = $port->history($channel, $page->nextCursor, 50);
            self::assertSame([$second->ref, $first->ref], array_column([...$page->messages, ...$rest->messages], 'ref'));
            $this->principal(self::PEER, self::SCHOOL);
            $held = $this->hold($port, $channel, 'SYNTHETIC-JOURNEY-HELD', 'journey-held', self::PEER);
            self::assertCount(3, $port->history($channel)->messages);
            $this->principal(self::OWNER, self::SCHOOL);
            $crashed = $this->releaseWorker($held, true);
            self::assertSame(73, $crashed->getExitCode(), $crashed->getErrorOutput().$crashed->getOutput());
            $this->moderationOwners->stop();
            $this->startModeration();
            $restarted = $this->releaseWorker($held, false);
            self::assertSame(0, $restarted->getExitCode(), $restarted->getErrorOutput().$restarted->getOutput());
            $released = json_decode($restarted->getOutput(), true, flags: JSON_THROW_ON_ERROR)['message'];
            $held->refresh();
            self::assertSame($held->released_message_ref, $released);
            self::assertSame(self::PEER, Message::query()->findOrFail($released)->sender_id);
            self::assertCount(4, $port->history($channel)->messages);
            $port->hide($channel, $first, self::OWNER);
            self::assertNotContains($first->ref, array_column($port->history($channel)->messages, 'ref'));
            $this->prescreenScenario('published');
            $before = $this->admissionState();

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-HOST-ROLLBACK', clientMessageId: 'journey-rollback');
                self::fail('SQL failure did not roll back');
            } catch (RuntimeException $error) {
                self::assertSame('MESSENGER_SEND_UNKNOWN', $error->getMessage());
                self::assertNull($error->getPrevious());
            }
            self::assertSame($before, $this->admissionState());
            $recovered = $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-RECOVERED', clientMessageId: 'journey-rollback');
            $port->removeMember($channel, self::PEER);
            $this->principal(self::PEER, self::SCHOOL);
            $before = $this->admissionState();
            $this->denies(fn () => $port->history($channel));
            $this->denies(fn () => $port->send($channel, self::PEER, 'SYNTHETIC-JOURNEY-REVOKED'));
            self::assertSame($before, $this->admissionState());
            $this->principal(self::OWNER, self::SCHOOL);
            $this->schoolOwner('revoke_staff');

            try {
                $this->denies(fn () => $port->history($channel));
                $this->denies(fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-JOURNEY-REVOKED'));
                self::assertSame($before, $this->admissionState());
            } finally {
                $this->schoolOwner('seed_staff');
            }
            self::assertSame($recovered->ref, $port->history($channel)->messages[0]['ref']);
            // Native realtime has one designated route. Its transport is an explicit boundary fixture.
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]));
            self::assertGreaterThan(0, $transport->attempts);
            $transport->unavailable = false;
            $deliveries = app(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
            DB::table($deliveries)->where('consumer_key', 'core.broadcast')->where('status', 'pending')->update(['available_at' => now()->subSecond()]);
            self::assertSame(0, Artisan::call('chatom:relay', ['--expect-tenant' => 'school:'.self::SCHOOL, '--limit' => 100]));
            $pending = DB::table('carrier_outbox')->whereNull('relayed_at')->count();
            for ($page = 0; $page <= intdiv($pending, 100) && DB::table('carrier_outbox')->whereNull('relayed_at')->exists(); $page++) {
                app(Relay::class)->publishPending();
            }
            foreach ([$first->ref, $second->ref, $third->ref, $released, $recovered->ref] as $message) {
                self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$message)->count());
                $event = $this->messengerEvent($message);
                self::assertStringNotContainsString('SYNTHETIC-', $event->payload);
                self::assertSame([], OwnerRuntimeFixture::catalogRecipients('messenger', $event->name, 1));
            }
            $diagnostics = implode("\n", $logs).Artisan::output();
            foreach (['SYNTHETIC-JOURNEY-', 'SYNTHETIC-HOST-ROLLBACK', $this->credentials[self::OWNER]['actor_credential']] as $private) {
                self::assertStringNotContainsString($private, $diagnostics);
            }
        });
    }

    public static function concurrentPortKeys(): array
    {
        return [['same'], ['different']];
    }

    #[DataProvider('concurrentPortKeys')]
    public function test_actual_port_concurrent_sends_preserve_order_and_strict_receipts(string $keys): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($keys): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $table = app(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('channels');
            // Resolve real owner prescreen first. Its in-progress response is not a native SQL race.
            // Both processes still enter MessengerPort and recheck that owner result before native send.
            foreach (array_unique(['concurrent-'.($keys === 'same' ? 'same' : '0'), 'concurrent-'.($keys === 'same' ? 'same' : '1')]) as $key) {
                $request = HeldMessageIdentity::request(self::SCHOOL, $channel->ref, self::OWNER, $key, 'SYNTHETIC-CONCURRENT');
                self::assertSame('published', app(PrescreenGate::class)->screen(['subject_type' => 'message', 'request_id' => $request,
                    'school_id' => self::SCHOOL, 'body' => 'SYNTHETIC-CONCURRENT', 'surface' => 'school_messenger', 'minor_surface' => true])['state']);
            }
            $workers = [];
            $names = [];
            DB::beginTransaction();

            try {
                DB::table($table)->where('id', $channel->ref)->lockForUpdate()->sole();
                foreach ([0, 1] as $i) {
                    $name = 'candidate-port-'.bin2hex(random_bytes(6));
                    $names[] = $name;
                    $key = 'concurrent-'.($keys === 'same' ? 'same' : $i);
                    $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/held-release-worker.php', json_encode([
                        'school' => self::SCHOOL, 'credential' => $this->credentials[self::OWNER]['actor_credential'], 'worker_name' => $name,
                        'send' => ['channel' => $channel->ref, 'sender' => self::OWNER, 'body' => 'SYNTHETIC-CONCURRENT', 'key' => $key],
                    ], JSON_THROW_ON_ERROR)], dirname(base_path(), 2), array_replace(getenv(), [
                        'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
                        'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username'),
                    ]));
                    $process->setTimeout(30);
                    $process->start();
                    $workers[] = $process;
                }
                $deadline = microtime(true) + 15;
                do {
                    DB::select('SELECT pg_stat_clear_snapshot()');
                    $waiting = DB::table('pg_stat_activity')->whereIn('application_name', $names)->where('wait_event_type', 'Lock')->count();

                    if ($waiting === 2) {
                        break;
                    }
                    usleep(20000);
                } while (microtime(true) < $deadline);
                self::assertSame(2, $waiting, implode("\n", array_map(static fn (Process $p): string => $p->getErrorOutput().$p->getOutput(), $workers)));
            } finally {
                DB::rollBack();
            }
            $results = [];
            foreach ($workers as $worker) {
                self::assertSame(0, $worker->wait(), $worker->getErrorOutput().$worker->getOutput());
                $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            self::assertCount(2, array_unique(array_column($results, 'backend')));
            self::assertSame(['community_runtime'], array_values(array_unique(array_column($results, 'login'))));
            $expected = $keys === 'same' ? 1 : 2;
            self::assertCount($expected, array_unique(array_column($results, 'message')));
            $history = $port->history($channel)->messages;
            self::assertCount($expected, $history);
            $positions = array_column($history, 'position');
            $sorted = $positions;
            rsort($sorted, SORT_NUMERIC);
            self::assertSame($sorted, $positions);
            self::assertCount($expected, array_unique($positions));
            foreach ($history as $message) {
                $this->messengerEvent($message['ref']);
                self::assertSame(1, DB::table($this->outbox())->where('event_id', 'message.created:'.$message['ref'])->count());
            }
            self::assertSame($results[0]['message'], $port->send($channel, self::OWNER, 'SYNTHETIC-CONCURRENT',
                clientMessageId: 'concurrent-'.($keys === 'same' ? 'same' : '0'))->ref);

            try {
                $port->send($channel, self::OWNER, 'SYNTHETIC-CHANGED', clientMessageId: 'concurrent-'.($keys === 'same' ? 'same' : '0'));
                self::fail('Changed concurrent key was accepted');
            } catch (ReceiptConflictException) {
                self::assertCount($expected, $port->history($channel)->messages);
            }
        });
    }

    public static function currentClassPolicyFacts(): array
    {
        return [['minor', 'teaching'], ['adult', 'teaching'], ['minor', 'enrollment'], ['adult', 'enrollment'],
            ['minor', 'class_inactive'], ['adult', 'class_inactive']];
    }

    #[DataProvider('currentClassPolicyFacts')]
    public function test_current_class_policy_denies_warm_history_and_send_after_owner_revoke(string $age, string $fact): void
    {
        $class = $this->classAdmissionHost($age);
        $this->school(self::SCHOOL, function () use ($class, $fact): void {
            $this->policy('teacher', 'student', MessagePermission::OwnClassOnly);
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::ClassChannel, self::SCHOOL, [self::OWNER, self::CHILD], classId: $class['class_id']);
            $port->send($channel, self::OWNER, 'SYNTHETIC-CURRENT-CLASS', clientMessageId: 'current-class');
            self::assertCount(1, $port->history($channel)->messages);
            match ($fact) {
                'teaching' => $this->schoolOwner('revoke_teaching', extra: ['subject_id' => $class['subject_id']]),
                'enrollment' => $this->schoolOwner('revoke_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => false]),
            };
            $before = $this->admissionState();

            try {
                $this->denies(fn () => $port->history($channel));
                $this->denies(fn () => $port->send($channel, self::OWNER, 'SYNTHETIC-CLASS-REVOKED'));
                self::assertSame($before, $this->admissionState());
                self::assertSame(1, Message::query()->where('channel_id', $channel->ref)->count());
            } finally {
                match ($fact) {
                    'teaching' => $this->schoolOwner('restore_teaching', extra: ['subject_id' => $class['subject_id'], 'class_id' => $class['class_id']]),
                    'enrollment' => $this->schoolOwner('restore_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]),
                    'class_inactive' => $this->schoolOwner('class_active', extra: ['class_id' => $class['class_id'], 'active' => true]),
                };
            }
            self::assertCount(1, $port->history($channel)->messages);
        });
    }

    private function classAdmissionHost(string $age, bool $transcript = false): array
    {
        $this->nativeHost(transcript: $transcript);
        $class = $this->familyClass();
        $this->identity('class_student_age', self::CHILD, ['band' => $age]);

        return $class;
    }

    public static function channelPublisherFacts(): array
    {
        return [['channel.created'], ['member.added']];
    }

    #[DataProvider('channelPublisherFacts')]
    public function test_channel_publishers_refuse_changed_native_facts_and_foreign_school_replay(string $event): void
    {
        $this->nativeHost();
        $record = $this->school(self::SCHOOL, function () use ($event): OutboxRecord {
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $record = $this->nativeChannelEvent($event, $channel->ref, $event === 'member.added' ? self::PEER : null);
            $changes = ['__time' => '2026-01-01T00:00:00Z', '__actor' => ['type' => 'account', 'id' => self::PEER], '__resource_revision' => 999];
            $changes += $event === 'channel.created'
                ? ['type' => 'direct', 'created_by' => ['type' => 'account', 'id' => self::PEER]]
                : ['role' => 'owner', 'member' => ['type' => 'account', 'id' => self::OTHER_CHILD]];
            $before = DB::table('carrier_outbox')->count();
            foreach ($changes as $key => $value) {
                $payload = $record->payload;
                $payload[$key] = $value;

                try {
                    $this->replayNative(new OutboxRecord($record->eventId, $record->event, $payload, $record->topic));
                    self::fail('Changed channel/member fact was accepted');
                } catch (RuntimeException $error) {
                    self::assertContains($error->getMessage(), ['MESSENGER_EVENT_SOURCE_MISMATCH', 'MESSENGER_EVENT_CONFLICT']);
                }
                self::assertSame($before, DB::table('carrier_outbox')->count());
            }
            self::assertTrue($this->replayNative($record));

            return $record;
        });
        $this->school(self::OTHER_SCHOOL, function () use ($record): void {
            $before = DB::table('carrier_outbox')->count();
            self::assertFalse($this->replayNative($record));
            self::assertSame($before, DB::table('carrier_outbox')->count());
        });
    }

    public static function bootstrapPublisherFaults(): array
    {
        return [['messenger.channel.created'], ['messenger.member.added']];
    }

    #[DataProvider('bootstrapPublisherFaults')]
    public function test_channel_publisher_sql_failure_rolls_back_metadata_roster_native_and_owner_facts_then_retries(string $event): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function () use ($event): void {
            $port = app(MessengerPort::class);
            $space = app(SpaceDefinitions::class)->get(SpaceId::from('default'));
            $tables = [$space->table('channels'), $space->table('members'), $this->outbox(), 'carrier_outbox'];
            $counts = static fn (): array => [...array_map(static fn (string $table): int => DB::table($table)->count(), $tables), ChannelMeta::query()->count()];
            $before = $counts();
            DB::select("SELECT set_config('candidate.messenger_event_fault',?,false)", [$event]);

            try {
                $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
                self::fail('Owning channel/member SQL failure did not abort creation');
            } catch (QueryException $error) {
                self::assertSame('P0001', $error->errorInfo[0]);
            } finally {
                DB::select("SELECT set_config('candidate.messenger_event_fault','off',false)");
            }
            self::assertSame($before, $counts());
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $this->owningChannelEvent('messenger.channel.created', $channel->ref);
            $this->owningChannelEvent('messenger.member.added', $channel->ref, self::OWNER);
            $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER);
        });
    }

    public function test_member_publisher_sql_failure_rolls_back_native_add_then_retries_without_a_partial_event(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $port = app(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $before = [DB::table($this->outbox())->count(), DB::table('carrier_outbox')->count()];
            DB::select("SELECT set_config('candidate.messenger_event_fault','messenger.member.added',false)");

            try {
                $port->addMember($channel, self::PEER);
                self::fail('Owning member SQL failure did not roll back native membership');
            } catch (QueryException $error) {
                self::assertSame('P0001', $error->errorInfo[0]);
            } finally {
                DB::select("SELECT set_config('candidate.messenger_event_fault','off',false)");
            }
            self::assertNull(app(Members::class)->find(new FindMember(ChannelId::from($channel->ref), ActorRef::of('account', self::PEER), SpaceId::from('default'))));
            self::assertSame($before, [DB::table($this->outbox())->count(), DB::table('carrier_outbox')->count()]);
            $port->addMember($channel, self::PEER);
            self::assertNotNull(app(Members::class)->find(new FindMember(ChannelId::from($channel->ref), ActorRef::of('account', self::PEER), SpaceId::from('default'))));
            $this->owningChannelEvent('messenger.member.added', $channel->ref, self::PEER);
        });
    }

    public function test_channel_publisher_does_not_adopt_native_channels_outside_the_owning_provisioning_call(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            $before = DB::table('carrier_outbox')->count();
            $native = app(Channels::class)->create(new CreateChannel('edufy_group', ActorRef::of('account', self::OWNER), SpaceId::from('default')));
            self::assertFalse(ChannelMeta::query()->where('chatom_channel_ref', $native->id->value)->exists());
            self::assertSame($before, DB::table('carrier_outbox')->count());
            self::assertFalse($this->replayNative($this->nativeChannelEvent('channel.created', $native->id->value)));
            self::assertFalse($this->replayNative($this->nativeChannelEvent('member.added', $native->id->value, self::OWNER)));
            $owned = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER]);
            $this->owningChannelEvent('messenger.channel.created', $owned->ref);
        });
    }

    public function test_channel_publishers_keep_school_scoped_direct_identity_and_kind_from_owning_metadata(): void
    {
        $this->nativeHost();
        $ids = [];
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            $this->school($school, function () use ($school, &$ids): void {
                $channel = app(MessengerPort::class)->direct(self::OWNER, self::PEER, $school);
                foreach ([['messenger.channel.created', null], ['messenger.member.added', self::PEER]] as [$name, $user]) {
                    $row = $this->owningChannelEvent($name, $channel->ref, $user);
                    self::assertSame($school, $row->origin_scope_id);
                    $ids[] = $row->id;
                }
            });
        }
        self::assertCount(4, array_unique($ids));
        $this->school(self::SCHOOL, function (): void {
            foreach ([ChannelKind::Group, ChannelKind::ParentChat] as $kind) {
                $channel = app(MessengerPort::class)->createChannel($kind, self::SCHOOL, [self::OWNER]);
                self::assertSame('edufy_group', $this->nativeChannelEvent('channel.created', $channel->ref)->payload['type']);
                $row = $this->owningChannelEvent('messenger.channel.created', $channel->ref);
                self::assertSame($kind->value, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['kind']);
            }
        });
    }

    public function test_channel_publishers_use_actual_owner_relay_and_restart_without_inventing_consumer_ack(): void
    {
        $this->nativeHost();
        $this->school(self::SCHOOL, function (): void {
            // Earlier scenarios share this run DB. Bound actual relay pages before
            // this case creates its own crash/restart publication batch.
            $pending = DB::table('carrier_outbox')->whereNull('relayed_at')->count();
            for ($page = 0; $page <= intdiv($pending, 100) && DB::table('carrier_outbox')->whereNull('relayed_at')->exists(); $page++) {
                app(Relay::class)->publishPending();
            }
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::OWNER, self::PEER]);
            $rows = DB::table('carrier_outbox')->where('payload->channel_ref', $channel->ref)->get();
            self::assertCount(3, $rows);
            $admin = DB::connection('fixture_admin');
            $alias = $admin->table('integration.principal_aliases')->where('alias', 'messenger')->sole();
            $admin->table('integration.principal_aliases')->where('alias', 'messenger')->delete();

            try {
                app(Relay::class)->publishPending();
                self::fail('Channel/member publication bypassed actual producer authority');
            } catch (QueryException $error) {
                self::assertSame('42501', $error->errorInfo[0]);
            } finally {
                $admin->table('integration.principal_aliases')->insert((array) $alias);
            }
            foreach ($rows as $row) {
                self::assertNull(DB::table('carrier_outbox')->where('id', $row->id)->value('relayed_at'));
                self::assertSame(0, $admin->table('integration.publications')->where('event_id', $row->id)->count());
            }
            $first = $this->eventPublicationWorker(true);
            self::assertSame(74, $first->getExitCode(), $first->getErrorOutput().$first->getOutput());
            $second = $this->eventPublicationWorker(false);
            self::assertSame(0, $second->getExitCode(), $second->getErrorOutput().$second->getOutput());
            self::assertSame(0, json_decode($second->getOutput(), true, flags: JSON_THROW_ON_ERROR)['published']);
            foreach ($rows as $row) {
                self::assertNotNull(DB::table('carrier_outbox')->where('id', $row->id)->value('relayed_at'));
                $publication = DB::connection('fixture_admin')->table('integration.publications')->where('event_id', $row->id)->sole();
                self::assertSame(['messenger', $row->name, 'community_runtime', self::SCHOOL],
                    [$publication->producer, $publication->name, $publication->publisher_role, $publication->school_id]);
                self::assertEquals(json_decode($row->payload, true), json_decode($publication->payload, true));
                self::assertSame([], OwnerRuntimeFixture::catalogRecipients('messenger', $row->name, 1));
                self::assertSame([], OwnerRuntimeFixture::deliveries($row->id));
                self::assertSame(0, DB::table('carrier_inbox')->where('event_id', $row->id)->count());
            }
        });
    }

    private function owningChannelEvent(string $name, string $channel, ?string $user = null): object
    {
        $rows = DB::table('carrier_outbox')->where('name', $name)->where('payload->channel_ref', $channel);

        if ($user !== null) {
            $rows->where('payload->user_id', $user);
        }
        self::assertSame(1, (clone $rows)->count());

        return $rows->sole();
    }

    private function nativeChannelEvent(string $event, string $channel, ?string $member = null): OutboxRecord
    {
        $query = DB::table($this->outbox())->where('event', $event)->where('topic', $channel);

        if ($member !== null) {
            $query->where('payload->member->id', $member);
        }
        $row = $query->sole();

        return new OutboxRecord($row->event_id, $row->event, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), $row->topic);
    }

    private function replayNative(OutboxRecord $record): bool
    {
        return DB::transaction(fn (): bool => app(NativeMessengerEvents::class)->consume(
            app(SpaceDefinitions::class)->get(SpaceId::from('default')), $record));
    }

    private function messengerEvent(string $message): object
    {
        $rows = DB::table('carrier_outbox')->where('name', 'messenger.message.sent')->where('payload->message_ref', $message);
        self::assertSame(1, (clone $rows)->count());

        return $rows->sole();
    }

    private function nativeMessageEvent(string $message): OutboxRecord
    {
        $row = DB::table($this->outbox())->where('event_id', 'message.created:'.$message)->sole();

        return new OutboxRecord($row->event_id, $row->event, json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR), $row->topic);
    }

    private function eventPublicationWorker(bool $crash): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/held-release-worker.php', json_encode([
            'school' => self::SCHOOL, 'credential' => $this->credentials[self::OWNER]['actor_credential'],
            'publish_messenger_events' => true, 'crash_after_publish' => $crash], JSON_THROW_ON_ERROR)],
            dirname(base_path(), 2), array_replace(getenv(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'),
                'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'), 'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username')]));
        $process->setTimeout(30);
        $process->run();

        return $process;
    }

    private function prescreenEffects(): int
    {
        return count(file($this->prescreenScenario.'.effects', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
    }

    private function prescreenStats(string $body, string $school = self::SCHOOL, ?string $reportId = null): array
    {
        $result = $this->moderationOwners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/chatom-transcript-prescreen.php',
            ['school' => $school, 'content_hash' => hash('sha256', $body), 'report_id' => $reportId]);
        self::assertSame('moderation_runtime', $result['login']);

        return $result;
    }

    private function prescreenScenario(string $mode, ?string $publishedBody = null): void
    {
        file_put_contents($this->prescreenScenario, json_encode(['mode' => $mode, 'published_body' => $publishedBody], JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function startModeration(): void
    {
        $this->moderationOwners = new OwnerApplications;
        $url = $this->moderationOwners->serve('moderation', [['caller' => 'community',
            'sha256' => hash('sha256', $this->moderationCredential), 'testing' => true,
            'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status', 'moderation.held_message_reports.open']],
            ['caller' => 'content', 'sha256' => hash('sha256', $this->moderationContentSecret), 'testing' => true,
                'operations' => ['moderation.prescreen.request', 'moderation.prescreen.status']]],
            ['EDUFY_CHATOM_PRESCREEN_SCENARIO' => $this->prescreenScenario]);
        putenv('COMMUNITY_MODERATION_URL='.$url);
        putenv('COMMUNITY_MODERATION_CREDENTIAL='.$this->moderationCredential);
    }

    private function nativeHost(bool $broadcast = false, bool $transcript = false): void
    {
        require_once dirname(base_path(), 2).'/tools/testing/OwnerApplications.php';
        $this->owners = new OwnerApplications;
        $oldUrl = getenv('COMMUNITY_IDENTITY_URL');
        $oldSecret = getenv('COMMUNITY_IDENTITY_CREDENTIAL');
        $secret = bin2hex(random_bytes(32));
        $this->identitySchoolSecret = bin2hex(random_bytes(32));
        $this->identityFilesSecret = bin2hex(random_bytes(32));
        $this->identityAiSecret = bin2hex(random_bytes(32));
        $this->identityContentSecret = bin2hex(random_bytes(32));
        $url = $this->owners->serve('identity', [
            ['caller' => 'community', 'sha256' => hash('sha256', $secret), 'testing' => true,
                'operations' => ['identity.principals.validate', 'identity.principal.resolve', 'identity.guardianship.read']],
            ['caller' => 'school', 'sha256' => hash('sha256', $this->identitySchoolSecret), 'testing' => true,
                'operations' => ['identity.guardianship.read']],
            ['caller' => 'files', 'sha256' => hash('sha256', $this->identityFilesSecret), 'testing' => true,
                'operations' => ['identity.principals.validate']],
            ['caller' => 'content', 'sha256' => hash('sha256', $this->identityContentSecret), 'testing' => true,
                'operations' => ['identity.principals.validate', 'identity.principal.resolve', 'identity.guardianship.read']],
            ['caller' => 'ai', 'sha256' => hash('sha256', $this->identityAiSecret), 'testing' => true,
                'operations' => ['identity.principals.validate', 'identity.principal.resolve', 'identity.consent.read', 'identity.guardianship.read']],
        ]);
        putenv('COMMUNITY_IDENTITY_URL='.$url);
        putenv('COMMUNITY_IDENTITY_CREDENTIAL='.$secret);
        $this->beforeApplicationDestroyed(function () use ($oldUrl, $oldSecret): void {
            $this->owners->stop();
            putenv($oldUrl === false ? 'COMMUNITY_IDENTITY_URL' : 'COMMUNITY_IDENTITY_URL='.$oldUrl);
            putenv($oldSecret === false ? 'COMMUNITY_IDENTITY_CREDENTIAL' : 'COMMUNITY_IDENTITY_CREDENTIAL='.$oldSecret);
        });
        foreach ([self::OWNER, self::PEER] as $id) {
            $this->credentials[$id] = $this->identity('issue', $id);
        }
        $this->schoolOwners = new OwnerApplications;
        $oldSchoolUrl = getenv('COMMUNITY_SCHOOL_URL');
        $oldSchoolSecret = getenv('COMMUNITY_SCHOOL_CREDENTIAL');
        $schoolSecret = bin2hex(random_bytes(32));
        $this->schoolAiSecret = bin2hex(random_bytes(32));
        $this->schoolContentSecret = bin2hex(random_bytes(32));
        $schoolUrl = $this->schoolOwners->serve('school', [['caller' => 'community', 'sha256' => hash('sha256', $schoolSecret),
            'testing' => true, 'operations' => ['school.actor_context.resolve', 'school.structure.read', 'school.enrollment.verify', 'school.club_membership.read']],
            ['caller' => 'content', 'sha256' => hash('sha256', $this->schoolContentSecret), 'testing' => true,
                'operations' => ['school.actor_context.resolve', 'school.enrollment.verify', 'school.structure.read']],
            ['caller' => 'ai', 'sha256' => hash('sha256', $this->schoolAiSecret), 'testing' => true, 'operations' => ['school.actor_context.resolve', 'school.enrollment.verify', 'school.structure.read']]],
            ['SCHOOL_IDENTITY_URL' => $url, 'SCHOOL_IDENTITY_CREDENTIAL' => $this->identitySchoolSecret]);
        putenv('COMMUNITY_SCHOOL_URL='.$schoolUrl);
        putenv('COMMUNITY_SCHOOL_CREDENTIAL='.$schoolSecret);
        $this->beforeApplicationDestroyed(function () use ($oldSchoolUrl, $oldSchoolSecret): void {
            $this->schoolOwners->stop();
            putenv($oldSchoolUrl === false ? 'COMMUNITY_SCHOOL_URL' : 'COMMUNITY_SCHOOL_URL='.$oldSchoolUrl);
            putenv($oldSchoolSecret === false ? 'COMMUNITY_SCHOOL_CREDENTIAL' : 'COMMUNITY_SCHOOL_CREDENTIAL='.$oldSchoolSecret);
        });
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $schoolId) {
            foreach ([self::OWNER, self::PEER] as $id) {
                $this->schoolOwner('seed_staff', $id, $schoolId);
            }
        }
        $this->prescreenScenario = storage_path('prescreen-scenario.json');
        $this->prescreenScenario('published');
        file_put_contents($this->prescreenScenario.'.effects', '');
        $this->moderationCredential = bin2hex(random_bytes(32));
        $this->moderationContentSecret = bin2hex(random_bytes(32));
        $oldModerationUrl = getenv('COMMUNITY_MODERATION_URL');
        $oldModerationCredential = getenv('COMMUNITY_MODERATION_CREDENTIAL');
        $this->startModeration();
        $this->beforeApplicationDestroyed(function () use ($oldModerationUrl, $oldModerationCredential): void {
            $this->moderationOwners->stop();
            putenv($oldModerationUrl === false ? 'COMMUNITY_MODERATION_URL' : 'COMMUNITY_MODERATION_URL='.$oldModerationUrl);
            putenv($oldModerationCredential === false ? 'COMMUNITY_MODERATION_CREDENTIAL' : 'COMMUNITY_MODERATION_CREDENTIAL='.$oldModerationCredential);
        });
        config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true,
            'chatom.migrations.path' => storage_path('candidate-native-migrations')]);

        if ($broadcast) {
            $this->app->singleton(CandidateBroadcast::class);
            Plugins::add($this->app, CandidateBroadcastPlugin::class);
            config(['chatom.drivers.broadcast' => 'candidate-fault']);
        }
        $this->app->register(MessengerChatomServiceProvider::class);
        ChatomConfig::override([]);
        self::assertInstanceOf(HttpPrescreenGate::class, app(PrescreenGate::class));
        self::assertInstanceOf(HttpHeldMessageReports::class, app(HeldMessageReports::class));
        self::assertInstanceOf(HttpSchoolCoreReaders::class, app(SchoolMembershipReader::class));
        self::assertInstanceOf(HttpClubReaders::class, app(ClubLeadership::class));
        self::assertInstanceOf(HttpPrincipalDirectory::class, app(PrincipalDirectory::class));
        self::assertStringStartsWith(base_path('vendor/edufy/messenger/'), (new ReflectionClass(app(PrincipalDirectory::class)))->getFileName());
        $core = dirname((new ReflectionClass(ChatomServiceProvider::class))->getFileName(), 2).'/database/migrations';
        $messenger = dirname((new ReflectionClass(MessengerServiceProvider::class))->getFileName(), 2).'/database/migrations';
        self::assertSame(0, Artisan::call('migrate', ['--path' => [$core, $messenger], '--realpath' => true, '--force' => true]), Artisan::output());

        if ($transcript && ! Schema::hasTable('chatom_agentools_sources')) {
            app(SchemaStepRunner::class)->up('default', 'agentools_chatom', '2026_10_31_000001_create_agentools_lifecycle');
        }
        // This fixture DDL runs before switching to community_runtime. The fault
        // occurs in the actual native INSERT, and rollback is performed by Chatom.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION candidate_message_fault() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.body='SYNTHETIC-HOST-ROLLBACK' THEN RAISE EXCEPTION 'SYNTHETIC_SQL_FAULT'; END IF;
    RETURN NEW;
END $$;
CREATE OR REPLACE TRIGGER candidate_message_fault AFTER INSERT ON chatom_messages
    FOR EACH ROW EXECUTE FUNCTION candidate_message_fault();
CREATE OR REPLACE FUNCTION candidate_messenger_event_fault() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.name=current_setting('candidate.messenger_event_fault',true)
        OR (NEW.name='messenger.message.sent' AND current_setting('candidate.messenger_event_fault',true)='on') THEN
        RAISE EXCEPTION 'SYNTHETIC_OWNER_EVENT_FAULT';
    END IF;
    RETURN NEW;
END $$;
CREATE OR REPLACE TRIGGER candidate_messenger_event_fault AFTER INSERT ON carrier_outbox
    FOR EACH ROW EXECUTE FUNCTION candidate_messenger_event_fault();
SQL);
        foreach ([self::SCHOOL, self::OTHER_SCHOOL] as $school) {
            app(TenantContext::class)->runFor(new TenantKey('school', $school), static function () use ($school): void {
                MessagePolicy::query()->updateOrCreate(['school_id' => $school, 'actor_role' => 'teacher', 'target_role' => 'teacher'],
                    ['permission' => MessagePermission::Allowed]);
            });
        }
        OwnerRuntimeFixture::connect();
        $this->beforeApplicationDestroyed(static fn () => OwnerRuntimeFixture::restore());
    }

    public function test_actual_ai_authority_requires_explicit_binding_current_consent_and_exact_student(): void
    {
        $this->classAdmissionHost('minor');
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $this->school(self::SCHOOL, function (): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $bindings = app(BindTranscript::class);
            $authority = app(TranscriptAuthority::class);
            $this->denies(fn () => $bindings->execute($channel));
            self::assertNull(ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->agentools_binding);
            $consent = $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'intake'));
            self::assertGreaterThanOrEqual(1, app(TranscriptChannelAccess::class)->current(
                $channel->ref, self::CHILD, 'synthetic.assistant', 'bind'));
            $facts = $bindings->execute($channel);
            self::assertSame(self::CHILD, $facts['subject_ref']);
            self::assertSame('synthetic.assistant', $facts['assistant_ref']);
            self::assertSame('edufy:chatom:channel:'.$channel->ref, $facts['session_ref']);
            self::assertSame('identity:consent:'.$consent['consent_id'], $facts['consent_ref']);
            self::assertTrue($facts['disclosure_required']);
            self::assertSame('ai.disclosure.assistant-label.v1', $facts['disclosure_policy_ref']);
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'intake'));
            self::assertSame($facts, $bindings->execute($channel));
            self::assertArrayNotHasKey('agentools_binding', ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->toArray());
            $this->denies(fn () => $authority->current($channel->ref, self::PEER, 'bind', $this->credentials[self::CHILD]['actor_credential']));
            $this->denies(fn () => $authority->current($channel->ref, self::PARENT, 'display'));
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'delivery'));
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'display'));
            $stored = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->agentools_binding;
            ksort($stored);
            ksort($facts);
            self::assertSame($facts, $stored);
            self::assertSame(0, Message::query()->where('channel_id', $channel->ref)->count());
        });
    }

    public function test_actual_ai_authority_rechecks_native_roster_archival_account_and_foreign_school(): void
    {
        $this->classAdmissionHost('minor');
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $channel = $this->school(self::SCHOOL, function (): MessengerChannelRef {
            $this->principal(self::CHILD, self::SCHOOL);
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $facts = app(BindTranscript::class)->execute($channel);
            $authority = app(TranscriptAuthority::class);
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'delivery'));
            $id = ChannelId::from($channel->ref);
            $space = SpaceId::from('default');
            $actor = ActorRef::of('account', self::CHILD);
            $native = app(Channels::class)->find(new FindChannel($id, $space));
            $archived = app(Channels::class)->archive(new ArchiveChannel($id, $actor, $native->revision, $space));
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'display'));
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'intake'));
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'delivery'));
            app(Channels::class)->unarchive(new UnarchiveChannel($id, $actor, $archived->revision, $space));
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'delivery'));
            app(Members::class)->add(new AddMember(channel: $id, member: ActorRef::of('account', self::PEER), actor: $actor, space: $space));
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'display'));
            app(Members::class)->remove(new RemoveMember(channel: $id, member: ActorRef::of('account', self::PEER), actor: $actor, space: $space));
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'delivery'));
            $this->identity('account_block', self::CHILD);
            $this->denies(fn () => $authority->current($channel->ref, self::CHILD, 'display'));
            $this->identity('restore_account', self::CHILD);
            self::assertSame($facts, $authority->current($channel->ref, self::CHILD, 'delivery'));

            return $channel;
        });
        $this->school(self::OTHER_SCHOOL, function () use ($channel): void {
            $this->denies(fn () => app(TranscriptAuthority::class)->current($channel->ref, self::CHILD, 'display'));
        });
    }

    public function test_plan2_host_authorization_uses_current_owners_and_explicit_channel_binding(): void
    {
        $this->classAdmissionHost('minor');
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $this->school(self::SCHOOL, function (): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $host = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
            self::assertStringStartsWith(base_path('vendor/edufy/messenger-transcript/'), (new ReflectionClass($host))->getFileName());
            $session = new SessionId(new TenantId('school-'.self::SCHOOL), 'edufy:chatom:channel:'.$channel->ref);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake'));
            $facts = app(BindTranscript::class)->execute($channel);
            $context = ExecutionContext::fromHost($host, $session, 'chatom.intake', new Correlation('host-trace', 'host-request'));
            self::assertSame(self::CHILD, $context->identity->actorRef->value);
            self::assertSame(self::CHILD, $context->identity->subjectRef->value);
            self::assertNull($context->identity->agentPrincipalRef);
            self::assertSame($facts['consent_ref'], $context->identity->consentRef->value);
            self::assertSame($facts['policy_revision'], $context->identity->policyRevision);
            self::assertSame($facts['authorization_ref'], $context->identity->authorizationRef->value);
            self::assertNull($context->identity->actingAs);
            // A fresh adapter reconstructs the same authority without a cached grant.
            $fresh = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
            $context->assertCurrent($fresh);
            foreach (['chatom.delivery', 'chatom.display'] as $purpose) {
                self::assertSame($facts['policy_revision'], $fresh->authorize($session, $purpose)->policyRevision);
            }
            foreach (['chatom.bind', 'action.execute', 'chatom.voice', 'chatom.intake.extra'] as $purpose) {
                $this->transcriptHostDenied(fn () => $host->authorize($session, $purpose));
            }
            $this->transcriptHostDenied(fn () => $host->authorize(new SessionId($session->tenant, 'other-session'), 'chatom.intake'));
            $this->transcriptHostDenied(fn () => $host->authorize(new SessionId(new TenantId('school-'.self::OTHER_SCHOOL), $session->value), 'chatom.intake'));
            DB::transaction(fn () => $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake')));
            config(['messenger.chatom.enabled' => false]);
            $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake'));
            config(['messenger.chatom.enabled' => true]);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $this->transcriptHostDenied(fn () => $context->assertCurrent($host));
            self::assertNotSame($facts['policy_revision'], $host->authorize($session, 'chatom.intake')->policyRevision);
            $this->principal(self::OWNER, self::SCHOOL);
            $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake'));
            $this->principal(self::CHILD, self::SCHOOL);
            $this->school(self::OTHER_SCHOOL, fn () => $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake')));
            self::assertSame(0, Message::query()->where('channel_id', $channel->ref)->count());
            self::assertFalse(Schema::hasTable('ai_sessions'));
        });
    }

    public static function transcriptHostRevokes(): array
    {
        return array_combine(['consent', 'credential', 'account', 'archive', 'roster', 'binding', 'outage'],
            array_map(static fn (string $cause): array => [$cause], ['consent', 'credential', 'account', 'archive', 'roster', 'binding', 'outage']));
    }

    #[DataProvider('transcriptHostRevokes')]
    public function test_plan2_host_authorization_rechecks_revoke_on_warm_and_fresh_adapters(string $cause): void
    {
        $this->classAdmissionHost('minor');
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $this->school(self::SCHOOL, function () use ($cause): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            app(BindTranscript::class)->execute($channel);
            $host = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
            $session = new SessionId(new TenantId('school-'.self::SCHOOL), 'edufy:chatom:channel:'.$channel->ref);
            $context = ExecutionContext::fromHost($host, $session, 'chatom.intake', new Correlation('revoke-trace', 'revoke-request'));
            match ($cause) {
                'consent' => $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]),
                'credential' => $this->identity('credential_revoke', self::CHILD, $this->credentials[self::CHILD]),
                'account' => $this->identity('account_block', self::CHILD),
                'archive' => app(Channels::class)->archive(new ArchiveChannel(ChannelId::from($channel->ref), ActorRef::of('account', self::CHILD),
                    app(Channels::class)->find(new FindChannel(ChannelId::from($channel->ref), SpaceId::from('default')))->revision, SpaceId::from('default'))),
                'roster' => app(Members::class)->add(new AddMember(channel: ChannelId::from($channel->ref), member: ActorRef::of('account', self::PEER),
                    actor: ActorRef::of('account', self::CHILD), space: SpaceId::from('default'))),
                'binding' => ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->forceFill(['agentools_binding' => null])->save(),
                'outage' => config(['messenger.ai.url' => 'http://127.0.0.1:1']),
            };
            $before = $this->transcriptHostCounts();
            $this->transcriptHostDenied(fn () => $context->assertCurrent($host));
            foreach ([$host, app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel])] as $adapter) {
                foreach (['chatom.intake', 'chatom.delivery'] as $purpose) {
                    $this->transcriptHostDenied(fn () => $adapter->authorize($session, $purpose));
                }
            }
            self::assertSame($before, $this->transcriptHostCounts());

            if ($cause === 'account') {
                $this->identity('restore_account', self::CHILD);
            }
        });
    }

    public static function transcriptHostRaces(): array
    {
        return ['unbind' => ['binding'], 'archive' => ['archive'], 'rebind policy' => ['policy'], 'principal revoke' => ['credential']];
    }

    #[DataProvider('transcriptHostRaces')]
    public function test_plan2_host_authorization_rejects_change_after_actual_ai_owner_io(string $cause): void
    {
        $this->classAdmissionHost('minor');
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $this->school(self::SCHOOL, function () use ($cause): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $channel = app(MessengerPort::class)->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            app(BindTranscript::class)->execute($channel);
            $session = new SessionId(new TenantId('school-'.self::SCHOOL), 'edufy:chatom:channel:'.$channel->ref);
            $owner = app(TranscriptAuthority::class);
            $afterCounts = null;
            $after = function () use ($cause, $channel, &$afterCounts): void {
                $meta = ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole();
                match ($cause) {
                    'binding' => $meta->forceFill(['agentools_binding' => null])->save(),
                    'policy' => $meta->forceFill(['agentools_binding' => array_replace($meta->agentools_binding, ['policy_revision' => 'changed-during-owner-io'])])->save(),
                    'archive' => app(Channels::class)->archive(new ArchiveChannel(ChannelId::from($channel->ref), ActorRef::of('account', self::CHILD),
                        app(Channels::class)->find(new FindChannel(ChannelId::from($channel->ref), SpaceId::from('default')))->revision, SpaceId::from('default'))),
                    'credential' => $this->identity('credential_revoke', self::CHILD, $this->credentials[self::CHILD]),
                };
                $afterCounts = $this->transcriptHostCounts();
            };
            $this->app->instance(TranscriptAuthority::class, new class($owner, $after) implements TranscriptAuthority
            {
                public function __construct(private TranscriptAuthority $owner, private Closure $after) {}

                public function current(string $channel, string $account, string $purpose, ?string $credential = null): array
                {
                    $facts = $this->owner->current($channel, $account, $purpose, $credential);
                    ($this->after)();

                    return $facts;
                }
            });
            $host = app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]);
            $this->transcriptHostDenied(fn () => $host->authorize($session, 'chatom.intake'));
            self::assertNotNull($afterCounts);
            self::assertSame($afterCounts, $this->transcriptHostCounts());

            if ($cause === 'binding') {
                self::assertNull(ChannelMeta::query()->where('chatom_channel_ref', $channel->ref)->sole()->agentools_binding);
            }
        });
    }

    private function transcriptHostDenied(Closure $operation): void
    {
        try {
            $operation();
            self::fail('PLAN2 host authorization accepted unavailable current authority');
        } catch (ContractViolation $failure) {
            self::assertContains($failure->errorCode, [ErrorCode::AccessDenied, ErrorCode::StaleContext]);
            self::assertSame($failure->errorCode->value, $failure->getMessage());
        }
    }

    private function transcriptHostCounts(): array
    {
        $counts = [];
        foreach (['chatom_messages', 'chatom_receipts', 'chatom_outbox', 'chatom_outbox_deliveries', 'carrier_outbox', 'carrier_inbox'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private array $aiEnvironment = [];

    /** @return array<string,array{bool}> */
    public static function textExportProfiles(): array
    {
        return ['plain-text' => [false], 'source-citation' => [true], 'owner-publications' => [true, true]];
    }

    #[DataProvider('textExportProfiles')]
    public function test_real_p10_text_journey_durable_consumer_ack_restart_retry_and_revoke(bool $citeInputSource, bool $ownerPublications = false): void
    {
        require_once dirname(__DIR__).'/Fixtures/transcript-text-fixture.php';
        require_once dirname(base_path(), 2).'/tools/testing/OwnerApplications.php';
        $schema = 'p10_'.bin2hex(random_bytes(8));
        $connection = config('database.connections.pgsql');
        $admin = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']),
            $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $admin->exec('CREATE SCHEMA "'.$schema.'"');
        new Migrator($admin, $schema)->migrate();
        \AgenToolsPlatform\Postgres\Context\Schema::install($admin, $schema);
        $admin->exec('GRANT USAGE ON SCHEMA "'.$schema.'" TO community_runtime');
        foreach ($admin->query("SELECT tablename FROM pg_tables WHERE schemaname='".$schema."'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if ($table === 'platform_migrations' || str_contains($table, 'schema_versions')) {
                continue;
            }
            $admin->exec('GRANT SELECT,INSERT,UPDATE,DELETE ON "'.$schema.'"."'.$table.'" TO community_runtime');
        }
        $commerce = new OwnerApplications;
        $commerceSecret = bin2hex(random_bytes(32));
        $commerceUrl = $commerce->serve('commerce', [['caller' => 'community', 'sha256' => hash('sha256', $commerceSecret),
            'testing' => true, 'operations' => ['commerce.reservations.reserve', 'commerce.reservations.status',
                'commerce.reservations.capture', 'commerce.reservations.release', 'commerce.reservations.renew']]]);
        $this->beforeApplicationDestroyed(static fn () => $commerce->stop());
        $account = $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php',
            ['action' => 'reuse_or_seed', 'school' => self::SCHOOL]);
        $moneyBefore = $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php',
            ['action' => 'read', 'account' => $account['account']]);
        self::assertSame('commerce_runtime', $account['login']);
        $root = storage_path('p10-'.bin2hex(random_bytes(6)));
        mkdir($root, 0o700);
        $options = ['school' => self::SCHOOL, 'schema' => $schema, 'payload_root' => $root,
            'cite_input_source' => $citeInputSource,
            'key' => base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES)), 'model_log' => $root.'/provider.jsonl',
            'commerce_url' => $commerceUrl, 'commerce_secret' => $commerceSecret];
        config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true, 'messenger.chatom.text.enabled' => true]);
        $this->app->instance(TranscriptTextSettings::class, TranscriptTextFixture::settings($options));
        $provider = $this->app->register(TranscriptTextServiceProvider::class);
        $class = $this->classAdmissionHost('minor', transcript: true);
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $publications = $ownerPublications ? $this->ownerPublicationHost($class) : null;
        $this->school(self::SCHOOL, function () use ($publications, $admin, $schema, $commerce, $account, $moneyBefore, $options, $provider, $citeInputSource): void {
            $this->principal(self::CHILD, self::SCHOOL);
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
            $port = resolve(MessengerPort::class);
            $channel = $port->createChannel(ChannelKind::Group, self::SCHOOL, [self::CHILD]);
            $options += ['credential' => $this->credentials[self::CHILD]['actor_credential'],
                'ai_url' => config('messenger.ai.url'), 'ai_secret' => config('messenger.ai.credential')];
            // Real pre-binding conversation history: no assistant target exists yet, so it creates no AI Turn.
            $previous = $port->send($channel, self::CHILD, 'SYNTHETIC-P10-HISTORY',
                clientMessageId: $citeInputSource ? 'p10-history-cited' : 'p10-history');
            resolve(BindTranscript::class)->execute($channel);

            if ($publications !== null) {
                $options += ['content_url' => config('messenger.content.url'), 'content_secret' => config('messenger.content.credential'),
                    'owner_references' => [$channel->ref => $publications['references']]];
                $this->app->instance(TranscriptTextSettings::class, TranscriptTextFixture::settings($options));
            }
            $provider->enable($channel);
            $source = $port->send($channel, self::CHILD, 'SYNTHETIC-P10-INPUT',
                clientMessageId: $citeInputSource ? 'p10-input-cited' : 'p10-input');
            $deliveries = resolve(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox_deliveries');
            $row = DB::table($deliveries)->where('consumer_key', 'agentools.chatom.input')
                ->where('payload->source->id', $source->ref)
                ->where('payload->source->channel_id', $channel->ref)->sole();
            $envelope = json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($source->ref, $envelope['source']['id']);
            self::assertSame('school:'.self::SCHOOL, $envelope['tenant']);
            $options['envelope'] = $envelope;
            $nativeInput = IncomingInput::fromArray($envelope);
            $runtime = resolve(TranscriptTextFactory::class)->input($nativeInput);
            $execution = ($runtime->context)('chatom.intake');
            $branch = new Ref($execution->session->tenant, $execution->session->value);
            $history = new NativeHistory(resolve(ViewerMessageReader::class),
                resolve(MessageSnapshotReader::class),
                app()->makeWith(TranscriptHostAuthorization::class, ['channel' => $channel]),
                new CanonicalHasher(resolve(CanonicalJson::class)),
                static fn ($current): TranscriptBinding => new TranscriptBinding($branch, $nativeInput->space,
                    ChannelId::from($channel->ref), ActorRef::of('account', $current->identity->actorRef->value),
                    $nativeInput->target->assistant, $nativeInput->tenant),
                new UtcInstant(gmdate('Y-m-d\TH:i:s\Z', time() + 300)));
            $exact = $history->current($execution, $branch, $source->ref, $nativeInput->revision);
            $read = $history->read($execution, $exact->source);
            self::assertSame(SourceStatus::Available, $read->status);
            self::assertSame('SYNTHETIC-P10-INPUT', $read->message?->text);
            $issuedCredentials = [$options['credential']];
            $workerTimings = [];
            $worker = function (string $action) use ($options, &$issuedCredentials, &$workerTimings): Process {
                // A restart is a new authenticated request. Never persist or extend the owner's 60-second credential.
                $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
                $this->principal(self::CHILD, self::SCHOOL);
                $request = $options;
                $request['credential'] = $this->credentials[self::CHILD]['actor_credential'];
                $issuedCredentials[] = $request['credential'];
                $process = new Process([PHP_BINARY, dirname(__DIR__).'/Fixtures/transcript-text-worker.php'], dirname(base_path(), 2),
                    array_replace(getenv(), ['DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
                        'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username')]));
                $process->setInput(json_encode($request + ['action' => $action], JSON_THROW_ON_ERROR));
                $process->setTimeout(120);
                $started = microtime(true);
                $process->run();
                $timing = ['action' => $action, 'elapsed_seconds' => microtime(true) - $started,
                    'exit' => $process->getExitCode(), 'credential_expired_at_exit' => new DateTimeImmutable($this->credentials[self::CHILD]['expires_at']) <= new DateTimeImmutable];
                $workerTimings[] = $timing;
                file_put_contents($options['payload_root'].'/worker-timings.jsonl', json_encode($timing, JSON_THROW_ON_ERROR)."\n", FILE_APPEND | LOCK_EX);

                return $process;
            };
            $count = static fn (string $table): int => (int) $admin->query('SELECT count(*) FROM "'.$schema.'"."'.$table.'"')->fetchColumn();
            $lineageCrash = $worker('lineage-crash');
            self::assertSame(84, $lineageCrash->getExitCode(), $lineageCrash->getErrorOutput().$lineageCrash->getOutput());
            self::assertSame([1, 1, 0], [$count('payload_refs'), $count('derived_payloads'), $count('runs')]);
            self::assertSame([], array_values(array_filter(glob($options['payload_root'].'/*') ?: [],
                static fn (string $path): bool => preg_match('/\A[a-f0-9]{64}\z/D', basename($path)) === 1)));
            $initialExpiry = $admin->query('SELECT retention_until FROM "'.$schema.'".payload_refs')->fetchColumn();
            DB::connection('fixture_admin')->table($deliveries)->where('delivery_id', $row->delivery_id)->update(['leased_until' => now()->subSecond()]);
            $crashed = $worker('intake-crash');
            self::assertSame(81, $crashed->getExitCode(), $crashed->getErrorOutput().$crashed->getOutput());
            self::assertSame([1, 1, 1, 1, 0], [$count('inbox'), $count('turns'), $count('runs'), $count('outbox'), $count('responses')]);
            self::assertSame([2, 3], [$count('payload_refs'), $count('derived_payloads')]);
            self::assertSame($initialExpiry, $admin->query('SELECT retention_until FROM "'.$schema.'".payload_refs WHERE id LIKE \'chatom:input:%\'')->fetchColumn());
            self::assertSame('leased', DB::table($deliveries)->where('delivery_id', $row->delivery_id)->value('status'));
            // Fault-clock stimulus only after the real worker died; preserve its payload, source key and possible effect.
            DB::connection('fixture_admin')->table($deliveries)->where('delivery_id', $row->delivery_id)->update(['leased_until' => now()->subSecond()]);
            $restarted = $worker('intake');
            self::assertSame(0, $restarted->getExitCode(), $restarted->getErrorOutput().$restarted->getOutput());
            self::assertSame('succeeded', DB::table($deliveries)->where('delivery_id', $row->delivery_id)->value('status'));
            self::assertSame([1, 1, 1, 1], [$count('inbox'), $count('turns'), $count('runs'), $count('outbox')]);
            self::assertFileDoesNotExist($options['model_log']);
            $responseCrash = null;

            if ($citeInputSource) {
                $responseCrash = $worker('response-crash');
                self::assertSame(85, $responseCrash->getExitCode(), $responseCrash->getErrorOutput().json_encode($workerTimings, JSON_THROW_ON_ERROR));
                self::assertSame([1, 1, 0], [$count('responses'), $count('delivery_intents'), $count('delivery_controls')]);
                $committedResponse = $admin->query('SELECT payload_ref_id,payload_hash FROM "'.$schema.'".responses')->fetch(PDO::FETCH_ASSOC);
                self::assertCount(1, file($options['model_log'], FILE_IGNORE_NEW_LINES));
            }
            $response = $worker('response');
            self::assertSame(0, $response->getExitCode(), $response->getErrorOutput().$response->getOutput().json_encode($workerTimings, JSON_THROW_ON_ERROR));

            if ($citeInputSource) {
                self::assertSame($committedResponse, $admin->query('SELECT payload_ref_id,payload_hash FROM "'.$schema.'".responses')->fetch(PDO::FETCH_ASSOC));
            }
            $key = json_decode($response->getOutput(), true, flags: JSON_THROW_ON_ERROR)['key'];
            self::assertSame([1, 1, 1], [$count('responses'), $count('delivery_intents'), $count('delivery_controls')]);
            self::assertSame([5, 9], [$count('payload_refs'), $count('derived_payloads')]);
            $lineageRows = $admin->query('SELECT p.id,d.source_ref,d.source_revision,d.session_id,d.dependency FROM "'.$schema.'".payload_refs p
                JOIN "'.$schema.'".derived_payloads d ON d.tenant_id=p.tenant_id AND d.payload_id=p.id ORDER BY p.id,d.source_ref')->fetchAll(PDO::FETCH_ASSOC);
            $actualSources = [];
            foreach ([$previous->ref, $source->ref] as $messageId) {
                $actualSources[] = 'chatom:source:'.BridgeKeys::hash(['space' => 'default',
                    'source' => ['owner' => 'chatom', 'id' => $messageId, 'channel_id' => $channel->ref]]);
            }
            foreach ($lineageRows as $link) {
                self::assertContains($link['source_ref'], $actualSources);
                self::assertSame(1, $link['source_revision']);
                self::assertSame('edufy:chatom:channel:'.$channel->ref, $link['session_id']);
                self::assertContains($link['dependency'], ['context', 'temporary-payloads']);
            }
            self::assertSame(0, $count('derived_cleanup_receipts'));
            self::assertSame(0, Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->count());
            $effects = file($options['model_log'], FILE_IGNORE_NEW_LINES);
            self::assertCount(1, $effects);
            $sent = $worker('send-crash');
            self::assertSame(82, $sent->getExitCode(), $sent->getErrorOutput().$sent->getOutput());
            self::assertSame(1, Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->count());
            self::assertSame('unknown', $admin->query('SELECT outcome FROM "'.$schema.'".delivery_intents')->fetchColumn());
            // This document came through the saved encrypted native export, not a typed-node fixture write.
            $content = Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->sole()->content;
            $citations = array_values(array_filter($content['content'] ?? [], static fn (array $node): bool => ($node['attrs']['ext'] ?? null) === 'agentools.ai-citation'));
            self::assertCount(($citeInputSource ? 1 : 0) + ($publications !== null ? 1 : 0), $citations);

            if ($citeInputSource) {
                self::assertSame($nativeInput->source->toArray(), SourceReference::fromArray($citations[0]['attrs']['data']['source'])->toArray());
                self::assertSame(3, $citations[0]['attrs']['version']);
                self::assertSame($nativeInput->revision, $citations[0]['attrs']['data']['source_revision']);
            }
            $admin->exec('UPDATE "'.$schema.'".delivery_controls SET version=version+1,lease_until=clock_timestamp()-interval \'1 second\'');
            $retried = $worker('send');
            self::assertSame(0, $retried->getExitCode(), $retried->getErrorOutput().$retried->getOutput());
            self::assertSame($key, json_decode($retried->getOutput(), true, flags: JSON_THROW_ON_ERROR)['key']);
            self::assertSame('success', $admin->query('SELECT outcome FROM "'.$schema.'".delivery_intents')->fetchColumn());
            self::assertSame(1, Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->count());
            self::assertSame($content, Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->sole()->content);
            self::assertCount(1, file($options['model_log'], FILE_IGNORE_NEW_LINES));
            self::assertCount(3, $port->history($channel)->messages);
            $replyId = (string) Message::query()->where('sender_type', 'agentools')->where('channel_id', $channel->ref)->sole()->getKey();
            $citationInstances = [['messageId' => $replyId, 'instanceId' => 'input-source',
                'space' => 'default', 'actorType' => 'account']];

            if ($citeInputSource) {
                self::assertSame(['source' => $nativeInput->source->toArray(), 'source_revision' => $nativeInput->revision],
                    resolve(TranscriptProjector::class)->projectForViewer(self::CHILD, $citationInstances)[$replyId]['input-source']);
            }

            if ($publications !== null) {
                $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
                $this->principal(self::CHILD, self::SCHOOL);
                $instances = array_map(static fn (int $i): array => ['messageId' => $replyId, 'instanceId' => 'owner-reference-'.$i,
                    'space' => 'default', 'actorType' => 'account'], [0, 1]);
                $visible = resolve(TranscriptProjector::class)->projectForViewer(self::CHILD, $instances)[$replyId];
                foreach ($publications['references'] as $i => $ref) {
                    self::assertSame($ref['source'], $visible['owner-reference-'.$i]['source']);
                }
                self::assertSame($publications['references'][0]['revision'], $visible['owner-reference-0']['source_revision']);
                foreach (['SYNTHETIC-CONTENT-STUDENT-SAFE', 'SYNTHETIC-CONTENT-TEACHER-PRIVATE', 'SYNTHETIC-PRIVATE-ARTIFACT-BODY'] as $private) {
                    self::assertStringNotContainsString($private, json_encode($content, JSON_THROW_ON_ERROR));
                }
                ($publications['edit'])();
                self::assertSame(['redacted' => true], resolve(TranscriptProjector::class)->projectForViewer(self::CHILD, $instances)[$replyId]['owner-reference-0']);
                self::assertSame($content, Message::query()->whereKey($replyId)->sole()->content);
            }
            $money = $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/ai-reservation.php', ['action' => 'read', 'account' => $account['account']]);
            self::assertSame([$moneyBefore['reservations'] + 1, $moneyBefore['captures'] + 1], [$money['reservations'], $money['captures']]);
            // A retained history source is an actual dependency even when the response's immediate input stays open.
            resolve(Messages::class)->delete(new DeleteMessage(
                MessageId::from($previous->ref), ActorRef::of('account', self::CHILD), DeleteScope::Everyone,
                1, SpaceId::from('default')));
            $historyClosure = $worker('invalidation');
            self::assertSame(0, $historyClosure->getExitCode(), $historyClosure->getErrorOutput().$historyClosure->getOutput());
            self::assertSame(1, $count('source_invalidation_receipts'));
            self::assertSame(false, $admin->query('SELECT cancelled FROM "'.$schema.'".delivery_controls')->fetchColumn());
            $staleHistory = $worker('send');
            self::assertSame(1, $staleHistory->getExitCode());
            self::assertSame('access_denied', json_decode($staleHistory->getErrorOutput(), true, flags: JSON_THROW_ON_ERROR)['code']);
            self::assertSame('success', $admin->query('SELECT outcome FROM "'.$schema.'".delivery_intents')->fetchColumn());
            self::assertSame([5, 9, 0], [$count('payload_refs'), $count('derived_payloads'), $count('derived_cleanup_receipts')]);
            self::assertCount(1, file($options['model_log'], FILE_IGNORE_NEW_LINES));
            resolve(Messages::class)->delete(new DeleteMessage(
                MessageId::from($source->ref), ActorRef::of('account', self::CHILD), DeleteScope::Everyone,
                $nativeInput->revision, SpaceId::from('default')));
            $invalidated = $worker('invalidation-crash');
            self::assertSame(83, $invalidated->getExitCode(), $invalidated->getErrorOutput().$invalidated->getOutput());
            self::assertSame(2, $count('source_invalidation_receipts'));
            $sourceFence = 'chatom:source:'.BridgeKeys::hash(['space' => 'default', 'source' => $nativeInput->source->toArray()]);
            $fence = $admin->prepare('SELECT closed FROM "'.$schema.'".source_fences WHERE id=:id');
            $fence->execute(['id' => $sourceFence]);
            self::assertSame(true, $fence->fetchColumn());
            self::assertSame(true, $admin->query('SELECT cancelled FROM "'.$schema.'".delivery_controls')->fetchColumn());
            self::assertSame('success', $admin->query('SELECT outcome FROM "'.$schema.'".delivery_intents')->fetchColumn());
            $lifecycleRows = DB::table($deliveries)->where('consumer_key', SourceLifecycle::DELIVERY)
                ->where('payload->source->id', $source->ref)->get();
            $sourceRow = $lifecycleRows->first(static fn ($row): bool => json_decode($row->payload, true, flags: JSON_THROW_ON_ERROR)['dependency'] === 'source');
            self::assertNotNull($sourceRow);
            self::assertSame('leased', $sourceRow->status);
            DB::connection('fixture_admin')->table($deliveries)->where('delivery_id', $sourceRow->delivery_id)
                ->update(['leased_until' => now()->subSecond()]);
            $sourceAck = $worker('invalidation');
            self::assertSame(0, $sourceAck->getExitCode(), $sourceAck->getErrorOutput().$sourceAck->getOutput());
            self::assertSame('succeeded', DB::table($deliveries)->where('delivery_id', $sourceRow->delivery_id)->value('status'));
            self::assertSame(2, $count('source_invalidation_receipts'));

            if ($citeInputSource) {
                // The actual producer's saved node loses its display grant after actual source deletion.
                self::assertSame(['redacted' => true],
                    resolve(TranscriptProjector::class)->projectForViewer(self::CHILD, $citationInstances)[$replyId]['input-source']);
            }
            self::assertSame(7, DB::table($deliveries)->where('consumer_key', SourceLifecycle::DELIVERY)
                ->where('payload->source->id', $source->ref)->where('delivery_id', '!=', $sourceRow->delivery_id)->where('status', 'pending')->count());
            self::assertCount(1, file($options['model_log'], FILE_IGNORE_NEW_LINES));
            self::assertSame('success', $admin->query('SELECT outcome FROM "'.$schema.'".delivery_intents')->fetchColumn());
            $before = [$count('runs'), $count('responses'), Message::query()->count()];
            $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => false]);
            $this->denies(fn () => $port->send($channel, self::CHILD, 'SYNTHETIC-P10-REVOKED', clientMessageId: 'p10-revoked'));
            $this->denies(fn () => $port->history($channel));

            try {
                $history->read($execution, $exact->source);
                self::fail('A revoked transcript disclosed its exact source text');
            } catch (ContractViolation $failure) {
                self::assertSame(ErrorCode::AccessDenied, $failure->errorCode);
            }
            $revoked = $worker('send');
            self::assertSame(1, $revoked->getExitCode());
            self::assertSame('access_denied', json_decode($revoked->getErrorOutput(), true, flags: JSON_THROW_ON_ERROR)['code']);
            self::assertSame($before, [$count('runs'), $count('responses'), Message::query()->count()]);
            self::assertCount(1, file($options['model_log'], FILE_IGNORE_NEW_LINES));
            $output = implode('', array_map(static fn (Process $process): string => $process->getOutput().$process->getErrorOutput(),
                array_filter([$lineageCrash, $crashed, $restarted, $responseCrash, $response, $sent, $retried, $historyClosure, $staleHistory, $invalidated, $sourceAck, $revoked])));
            self::assertStringNotContainsString('SYNTHETIC-P10-', $output);
            foreach ($issuedCredentials as $credential) {
                self::assertStringNotContainsString($credential, $output);
            }
            foreach ($workerTimings as $timing) {
                self::assertFalse($timing['credential_expired_at_exit'], json_encode($timing, JSON_THROW_ON_ERROR));
            }
        });
    }

    /** Actual owner apps, current human grants and accepted publication custody; all material is synthetic. */
    private function ownerPublicationHost(array $class): array
    {
        $year = $this->schoolOwner('class_year_current', extra: $class + ['current' => true]);
        $platform = new OwnerApplications;
        $commerce = new OwnerApplications;
        $ai = new OwnerApplications;
        $content = new OwnerApplications;
        $platformContentSecret = bin2hex(random_bytes(32));
        $platformAiSecret = bin2hex(random_bytes(32));
        $commerceSecret = bin2hex(random_bytes(32));
        $platformUrl = $platform->serve('platform', [
            ['caller' => 'content', 'sha256' => hash('sha256', $platformContentSecret), 'testing' => true,
                'operations' => ['platform.scope_level_registry.active_levels_for']],
            ['caller' => 'ai', 'sha256' => hash('sha256', $platformAiSecret), 'testing' => true,
                'operations' => ['platform.erasure_review_source.requests']],
        ]);
        $platform->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
        $commerceUrl = $commerce->serve('commerce', [['caller' => 'ai', 'sha256' => hash('sha256', $commerceSecret),
            'testing' => true, 'operations' => ['commerce.entitlements.check']]]);
        $entitlement = $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php',
            ['school' => self::SCHOOL, 'enabled' => true]);
        $aiEnvironment = $this->aiEnvironment + ['AI_PLATFORM_URL' => $platformUrl, 'AI_PLATFORM_CREDENTIAL' => $platformAiSecret,
            'AI_COMMERCE_URL' => $commerceUrl, 'AI_COMMERCE_CREDENTIAL' => $commerceSecret];
        $aiSecret = bin2hex(random_bytes(32));
        $aiUrl = $ai->serve('ai', [['caller' => 'community', 'sha256' => hash('sha256', $aiSecret),
            'testing' => true, 'operations' => ['ai.chat_transcript.authority', 'ai.artifacts.visibility']]], $aiEnvironment);
        config(['messenger.ai.url' => $aiUrl, 'messenger.ai.credential' => $aiSecret]);
        $contentEnvironment = [
            'CONTENT_CHAT_TRANSCRIPT_ENABLED' => 'true',
            'CONTENT_IDENTITY_URL' => getenv('COMMUNITY_IDENTITY_URL'), 'CONTENT_IDENTITY_CREDENTIAL' => $this->identityContentSecret,
            'CONTENT_SCHOOL_URL' => getenv('COMMUNITY_SCHOOL_URL'), 'CONTENT_SCHOOL_CREDENTIAL' => $this->schoolContentSecret,
            'CONTENT_PLATFORM_URL' => $platformUrl, 'CONTENT_PLATFORM_CREDENTIAL' => $platformContentSecret,
            'CONTENT_MODERATION_URL' => getenv('COMMUNITY_MODERATION_URL'), 'CONTENT_MODERATION_CREDENTIAL' => $this->moderationContentSecret,
            'EDUFY_CHATOM_PRESCREEN_SCENARIO' => $this->prescreenScenario,
        ];
        $contentSecret = bin2hex(random_bytes(32));
        $contentUrl = $content->serve('content', [['caller' => 'community', 'sha256' => hash('sha256', $contentSecret),
            'testing' => true, 'operations' => ['content.visibility.check']]], $contentEnvironment);
        config(['messenger.content.url' => $contentUrl, 'messenger.content.credential' => $contentSecret]);
        $entry = $content->run('content', 'modules/content/ContentStudio/tests/Fixtures/transcript-content.php',
            ['action' => 'create', 'school' => self::SCHOOL, 'actor' => self::OWNER], $contentEnvironment);
        self::assertSame('content_runtime', $entry['login']);
        self::assertFalse($entry['foreign_identity_loaded']);
        $moderation = $this->moderationOwners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
            ['action' => 'inspect', 'actor' => self::OWNER, 'school' => self::SCHOOL, 'verdict' => $entry['prescreen']]);

        if (($moderation['verdict']['verdict'] ?? null) === 'held') {
            // If the actual prescreen holds this class, complete its real queue; never invent accepted basis rows.
            $this->moderationOwners->run('moderation', 'modules/moderation/Moderation/tests/Fixtures/kb-producer.php',
                ['action' => 'resolve', 'actor' => self::OWNER, 'school' => self::SCHOOL, 'verdict' => $entry['prescreen']]);
        }
        $entry = $content->run('content', 'modules/content/ContentStudio/tests/Fixtures/transcript-content.php',
            ['action' => 'publish', 'school' => self::SCHOOL, 'actor' => self::OWNER, 'id' => $entry['id']], $contentEnvironment);
        self::assertSame('published', $entry['state']);
        self::assertNotNull($entry['verdict']);
        $this->identity('transcript_consent', self::CHILD, ['school' => self::SCHOOL, 'granted' => true]);
        $artifact = $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
            ['action' => 'create', 'school' => self::SCHOOL, 'student' => self::CHILD], $aiEnvironment);
        self::assertSame('ai_runtime', $artifact['login']);
        $this->beforeApplicationDestroyed(function () use ($ai, $artifact, $aiEnvironment, $content, $entry, $contentEnvironment,
            $platform, $commerce, $entitlement, $class, $year): void {
            try {
                $ai->run('ai', 'modules/ai/AiCore/tests/Fixtures/transcript-artifact.php',
                    ['action' => 'cleanup', 'school' => self::SCHOOL, 'student' => self::CHILD, 'id' => $artifact['id']], $aiEnvironment);
                $content->run('content', 'modules/content/ContentStudio/tests/Fixtures/transcript-content.php',
                    ['action' => 'cleanup', 'school' => self::SCHOOL, 'actor' => self::OWNER, 'id' => $entry['id']], $contentEnvironment);
                $commerce->run('commerce', 'modules/commerce/Billing/tests/Fixtures/transcript-artifact-entitlement.php',
                    ['action' => 'cleanup', 'school' => self::SCHOOL] + $entitlement);
            } finally {
                $this->schoolOwner('class_year_current', extra: $class + ['current' => $year['previous']]);
                $content->stop();
                $ai->stop();
                $commerce->stop();
                $platform->stop();
            }
        });
        $section = new ContentSectionReference($entry['id'], self::CHILD, $class['class_id'], 0);

        return ['references' => [
            ['source' => ['owner' => 'knowledge', 'id' => $section->id()], 'revision' => $entry['revision']],
            ['source' => ['owner' => 'artifacts', 'id' => $artifact['id']], 'revision' => null],
        ], 'entry' => $entry, 'section' => $section,
            'diagnose' => static fn (string $actor, string $credential): array => $content->run('content',
                'modules/content/ContentStudio/tests/Fixtures/transcript-content.php', ['action' => 'diagnose',
                    'school' => self::SCHOOL, 'actor' => $actor, 'learner' => self::CHILD, 'class' => $class['class_id'], 'id' => $entry['id']],
                $contentEnvironment + ['TEST_CONTENT_ACTOR_CREDENTIAL' => $credential]),
            'edit' => static fn (): array => $content->run('content', 'modules/content/ContentStudio/tests/Fixtures/transcript-content.php',
                ['action' => 'archive', 'school' => self::SCHOOL, 'actor' => self::OWNER, 'id' => $entry['id']], $contentEnvironment)];
    }

    public function test_content_sections_require_current_human_policy_and_explicit_student_safe_classification(): void
    {
        $this->app->register(TranscriptServiceProvider::class);
        $class = $this->classAdmissionHost('minor', transcript: true);
        $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
        $this->aiHost();
        $published = $this->ownerPublicationHost($class);
        $this->app->register(MessengerTranscriptServiceProvider::class);
        $this->school(self::SCHOOL, function () use ($published, $class): void {
            $read = resolve(ContentReferenceVisibility::class);
            $safe = $published['section']->id();
            $private = (new ContentSectionReference($published['entry']['id'], self::CHILD, $class['class_id'], 1))->id();
            $unknown = (new ContentSectionReference($published['entry']['id'], self::CHILD, $class['class_id'], 2))->id();
            foreach ([self::CHILD, self::OWNER, self::PARENT] as $actor) {
                $this->credentials[$actor] = $this->identity('issue', $actor);
                $this->principal($actor, self::SCHOOL);
                $rows = $read->read($actor, [$safe, $private, $unknown], 'transcript.export');

                if (! $rows[$safe]['visible']) {
                    $client = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
                        new OwnerEndpoint('community', 'content', config('messenger.content.url'), config('messenger.content.credential'), true));
                    $reply = $client->call('content.visibility.check', ['object_type' => 'kb_entry', 'object_id' => $published['entry']['id'],
                        'account_id' => $actor, 'learner_id' => self::CHILD, 'class_id' => $class['class_id'], 'section_index' => 0,
                        'requested_revision' => null, 'purpose' => 'transcript.export'], new CallContext(
                            CallContext::uuid(), CallContext::uuid(),
                            ['type' => 'school', 'owner' => 'content', 'id' => self::SCHOOL, 'purpose' => 'visibility.check'],
                            actorCredential: $this->credentials[$actor]['actor_credential']));
                    self::fail(json_encode(['wire_error' => $reply->error, 'wire_result' => $reply->data,
                        'local' => ($published['diagnose'])($actor, $this->credentials[$actor]['actor_credential'])], JSON_THROW_ON_ERROR));
                }
                self::assertSame('SYNTHETIC-CONTENT-STUDENT-SAFE', $rows[$safe]['passage']);
                self::assertFalse($rows[$private]['visible']);
                self::assertFalse($rows[$unknown]['visible']);
                self::assertNull($read->read($actor, [$safe])[$safe]['passage']);
            }
            $this->principal(self::OWNER, self::SCHOOL);
            $this->schoolOwner('revoke_teaching', extra: $class);
            self::assertFalse($read->read(self::OWNER, [$safe])[$safe]['visible']);
            $this->schoolOwner('restore_teaching', extra: $class);
            self::assertTrue($read->read(self::OWNER, [$safe])[$safe]['visible']);
            $this->principal(self::PARENT, self::SCHOOL);
            $this->identity('revoke_parent_link', self::PARENT, ['link_id' => $class['link_id']]);
            self::assertFalse($read->read(self::PARENT, [$safe])[$safe]['visible']);
            $this->identity('prepare_family', self::PARENT, ['student' => self::CHILD, 'other_student' => self::OTHER_CHILD]);
            self::assertTrue($read->read(self::PARENT, [$safe])[$safe]['visible']);
            $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
            $this->principal(self::CHILD, self::SCHOOL);
            self::assertFalse($read->read(self::OWNER, [$safe])[$safe]['visible']);
            $this->schoolOwner('class_year_current', extra: $class + ['current' => false]);
            self::assertFalse($read->read(self::CHILD, [$safe])[$safe]['visible']);
            $this->schoolOwner('class_year_current', extra: $class + ['current' => true]);
            $this->identity('class_student_age', self::CHILD, ['band' => 'adult']);
            $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
            $this->principal(self::CHILD, self::SCHOOL);
            self::assertFalse($read->read(self::CHILD, [$safe])[$safe]['visible']);
            $this->identity('class_student_age', self::CHILD, ['band' => 'minor']);
            $this->credentials[self::CHILD] = $this->identity('issue', self::CHILD);
            $this->principal(self::CHILD, self::SCHOOL);
            $this->schoolOwner('revoke_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]);
            self::assertFalse($read->read(self::CHILD, [$safe])[$safe]['visible']);
            $this->schoolOwner('restore_class_enrollment', self::CHILD, extra: ['class_id' => $class['class_id']]);
            self::assertTrue($read->read(self::CHILD, [$safe])[$safe]['visible']);
            ($published['edit'])();
            self::assertFalse($read->read(self::CHILD, [$safe])[$safe]['visible']);
            self::assertFalse(resolve(ContentReferenceVisibility::class)->read(self::CHILD, [$safe])[$safe]['visible']);
        });
    }

    private function aiHost(): void
    {
        $community = new CandidateCommunityHttp;
        $ai = new OwnerApplications;
        $communitySecret = bin2hex(random_bytes(32));
        $aiSecret = bin2hex(random_bytes(32));
        $url = $community->serve([['caller' => 'ai', 'sha256' => hash('sha256', $communitySecret),
            'testing' => true, 'operations' => ['community.visibility.check']]],
            ['MESSENGER_DRIVER' => 'chatom', 'MESSENGER_CHATOM_ENABLED' => 'true']);
        $this->aiEnvironment = [
            'AI_IDENTITY_URL' => getenv('COMMUNITY_IDENTITY_URL'), 'AI_IDENTITY_CREDENTIAL' => $this->identityAiSecret,
            'AI_SCHOOL_URL' => getenv('COMMUNITY_SCHOOL_URL'), 'AI_SCHOOL_CREDENTIAL' => $this->schoolAiSecret,
            'AI_COMMUNITY_URL' => $url, 'AI_COMMUNITY_CREDENTIAL' => $communitySecret,
            'AI_CHATOM_TRANSCRIPT_ENABLED' => 'true', 'AI_CHATOM_ASSISTANT_REF' => 'synthetic.assistant',
        ];
        $aiUrl = $ai->serve('ai', [['caller' => 'community', 'sha256' => hash('sha256', $aiSecret),
            'testing' => true, 'operations' => ['ai.chat_transcript.authority']]], $this->aiEnvironment);
        config(['messenger.ai.url' => $aiUrl, 'messenger.ai.credential' => $aiSecret]);
        $this->beforeApplicationDestroyed(static function () use ($community, $ai): void {
            $ai->stop();
            $community->stop();
        });
    }

    private function filesHost(): void
    {
        $community = new CandidateCommunityHttp;
        $files = new OwnerApplications;
        $communitySecret = bin2hex(random_bytes(32));
        $filesSecret = bin2hex(random_bytes(32));
        $url = $community->serve([['caller' => 'files', 'sha256' => hash('sha256', $communitySecret),
            'testing' => true, 'operations' => ['community.visibility.check']]],
            ['MESSENGER_DRIVER' => 'chatom', 'MESSENGER_CHATOM_ENABLED' => 'true']);
        $filesUrl = $files->serve('files', [['caller' => 'community', 'sha256' => hash('sha256', $filesSecret),
            'testing' => true, 'operations' => ['files.references.visibility']]], [
                'FILES_WIRE_IDENTITY_URL' => getenv('COMMUNITY_IDENTITY_URL'),
                'FILES_WIRE_IDENTITY_CREDENTIAL' => $this->identityFilesSecret,
                'FILES_WIRE_COMMUNITY_URL' => $url, 'FILES_WIRE_COMMUNITY_CREDENTIAL' => $communitySecret,
            ]);
        config(['messenger.files.url' => $filesUrl, 'messenger.files.credential' => $filesSecret]);
        $old = ['COMMUNITY_FILES_URL' => getenv('COMMUNITY_FILES_URL'), 'COMMUNITY_FILES_CREDENTIAL' => getenv('COMMUNITY_FILES_CREDENTIAL')];
        putenv('COMMUNITY_FILES_URL='.$filesUrl);
        putenv('COMMUNITY_FILES_CREDENTIAL='.$filesSecret);
        $this->beforeApplicationDestroyed(static function () use ($community, $files, $old): void {
            $files->stop();
            $community->stop();
            foreach ($old as $name => $value) {
                putenv($value === false ? $name : $name.'='.$value);
            }
        });
    }

    private function filesOwner(string $action, string $message): array
    {
        $owner = new OwnerApplications;
        $result = $owner->run('files', 'modules/files/Files/tests/Fixtures/chatom-transcript-files.php',
            ['action' => $action, 'actor' => self::OWNER, 'school' => self::SCHOOL, 'message' => $message,
                'revision' => Message::query()->findOrFail($message)->revision]);
        self::assertSame('files_runtime', $result['login']);

        return $result;
    }

    private function outbox(): string
    {
        return app(SpaceDefinitions::class)->get(SpaceId::from('default'))->table('outbox');
    }

    private function school(string $school, Closure $work): mixed
    {
        return app(TenantContext::class)->runFor(new TenantKey('school', $school), function () use ($school, $work): mixed {
            $this->principal(self::OWNER, $school);

            return $work();
        });
    }

    private function principal(string $id, string $school): void
    {
        $this->app->make('request')->headers->set('X-Actor-Credential', $this->credentials[$id]['actor_credential']);
    }

    private function identity(string $action, string $account = self::OWNER, array $extra = []): array
    {
        $result = $this->owners->run('identity', 'modules/identity/Identity/tests/Fixtures/chatom-transcript-principal.php',
            ['action' => $action, 'account' => $account] + $extra);
        self::assertSame('identity_runtime', $result['login']);

        return $result;
    }

    private function schoolOwner(string $action, string $actor = self::OWNER, string $school = self::SCHOOL, array $extra = []): array
    {
        $result = $this->schoolOwners->run('school', 'modules/school/Contingent/tests/Fixtures/chatom-transcript-school.php',
            ['action' => $action, 'actor' => $actor, 'school' => $school] + $extra);
        self::assertSame('school_runtime', $result['login']);

        return $result;
    }
}

/** A second HTTP process of the current owner, using the same guarded runtime as the existing worker tests. */
final class CandidateCommunityHttp
{
    private mixed $process = null;

    public function serve(array $credentials, array $extra): string
    {
        $address = OwnerApplications::address();
        $env = array_replace(getenv(), $extra, [
            'DB_USERNAME' => getenv('EDUFY_TEST_OWNER_RUNTIME'), 'DB_PASSWORD' => getenv('EDUFY_TEST_OWNER_PASSWORD'),
            'EDUFY_TEST_DB_OWNER' => config('database.connections.fixture_admin.username'), 'DB_SCHEMA' => 'community',
            'EDUFY_TEST_PROVIDERS' => '', 'EDUFY_TEST_WIRE_CREDENTIALS' => json_encode($credentials, JSON_THROW_ON_ERROR),
        ]);
        unset($env['PHP_CLI_SERVER_WORKERS']);
        $log = storage_path('community-file-acl-server.log');
        $this->process = proc_open([PHP_BINARY, '-S', $address, dirname(__DIR__).'/Fixtures/chatom-visibility-router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(base_path(), 2), $env);

        if (! is_resource($this->process)) {
            throw new RuntimeException('The current community HTTP fixture did not start.');
        }
        fclose($pipes[0]);
        for ($i = 0; $i < 100; $i++) {
            $socket = @stream_socket_client('tcp://'.$address, $errno, $error, 0.05);

            if ($socket !== false) {
                fclose($socket);

                return 'http://'.$address;
            }
            usleep(20000);
        }
        $this->stop();

        throw new RuntimeException('The current community HTTP fixture did not become ready.');
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
            $this->process = null;
        }
    }
}

/** A failing transport boundary, not a replacement for the host driver or its durable relay. */
final class CandidateBroadcast implements BroadcastDriver
{
    public bool $unavailable = false;

    public int $attempts = 0;

    /** @var list<string> */
    public array $delivered = [];

    public function toChannel(SpaceId $space, string $channelId, string $event, array $payload): void
    {
        $this->attempts++;

        if ($this->unavailable) {
            throw new RuntimeException('SYNTHETIC-TRANSPORT-TEXT');
        }
        $this->delivered[] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    public function toUser(ActorRef $actor, string $event, array $payload): void {}

    public function toPresence(SpaceId $space, string $channelId, string $event, array $payload): void {}
}

final class CandidateBroadcastFactory implements DriverFactory
{
    public function make(Container $container, DriverKind $kind, string $name): object
    {
        return $container->make(CandidateBroadcast::class);
    }
}

final class CandidateBroadcastPlugin implements Plugin
{
    public function manifest(): PluginManifest
    {
        return new PluginManifest('candidate.transport');
    }

    public function register(PluginRegistrar $registrar): void
    {
        $registrar->driver(DriverKind::Broadcast, 'candidate-fault', CandidateBroadcastFactory::class);
    }
}
