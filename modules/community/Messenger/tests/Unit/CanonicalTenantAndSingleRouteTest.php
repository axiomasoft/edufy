<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use AgenTools\Chatom\Bridge\AgentRouteGuard;
use AgenTools\Chatom\Bridge\BridgeScope;
use AgenTools\Chatom\Bridge\ChannelEventCursor;
use AgenTools\Chatom\Bridge\ChatomHistorySource;
use AgenTools\Chatom\Bridge\IncomingConsumer;
use AgenTools\Chatom\Bridge\TextResponsePublisher;
use AgenTools\Chatom\Contracts\IncomingSelection;
use AgenTools\Chatom\Contracts\OwnerVisibility;
use AgenTools\Chatom\Contracts\TenantMapping;
use AgenTools\Chatom\Data\IncomingInput;
use AgenTools\Chatom\Data\IncomingTarget;
use AgenTools\Chatom\Data\SourceReference;
use AgenTools\Chatom\Schema\AgentRoutesSchema;
use AgenTools\Chatom\SourceAccess;
use AgenTools\Chatom\TranscriptProjector;
use AgenTools\Ports\HistorySource;
use AgenToolsPlatform\Core\Common\Ref;
use AgenToolsPlatform\Core\Common\SessionId;
use AgenToolsPlatform\Core\Common\TenantId;
use AgenToolsPlatform\Core\Security\Correlation;
use AgenToolsPlatform\Core\Security\ExecutionContext;
use AgenToolsPlatform\Core\Security\HostAuthorization;
use AgenToolsPlatform\Core\Security\HostIdentity;
use Chatom\Actors\Data\ActorRef;
use Chatom\Authorization\Contracts\ChannelAccess;
use Chatom\Channels\Data\ChannelId;
use Chatom\Documents\Data\MessageDocument;
use Chatom\Messages\Contracts\MessageSnapshotReader;
use Chatom\Messages\Contracts\ViewerMessageReader;
use Chatom\Messages\Data\MessageId;
use Chatom\Messages\Data\MessageSnapshot;
use Chatom\Messages\Enums\MessageReadVisibility;
use Chatom\Messages\Enums\MessageStatus;
use Chatom\Messages\Enums\MessageType;
use Chatom\Spaces\Contracts\SpaceDefinitions;
use Chatom\Spaces\Contracts\SpaceTransactions;
use Chatom\Spaces\Contracts\TenantContext as NativeContext;
use Chatom\Spaces\Data\SpaceId;
use Chatom\Spaces\Data\TenantKey as NativeKey;
use Chatom\Spaces\Space;
use DateTimeImmutable;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Messenger\Application\Ports\Files\FileReferenceVisibility;
use Messenger\Infrastructure\Chatom\EdufyChatomBridgeServiceProvider;
use Messenger\Infrastructure\Chatom\InvalidTenantScopeException;
use Messenger\Infrastructure\Chatom\SchoolOutboxSelection;
use Messenger\Infrastructure\Chatom\SchoolTranscriptTenantMapping;
use Messenger\Infrastructure\Chatom\SchoolTranscriptVisibility;
use Messenger\Infrastructure\Chatom\TranscriptOwnerVisibility;
use Messenger\MessengerServiceProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\WithEnvironmentVariable;
use PHPUnit\Framework\TestCase;

final class CanonicalTenantAndSingleRouteTest extends TestCase
{
    private const SCHOOL = '01920000-0000-7000-8000-0000000000ab';

    private const MESSAGE = '01920000-0000-7000-8000-000000000002';

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 2).'/src/Infrastructure/Chatom/EdufyChatomBridgeServiceProvider.php';
        require_once dirname(__DIR__, 2).'/integrations/transcript/src/SchoolTranscriptTenantMapping.php';
    }

    public function test_legacy_and_native_tenants_produce_one_canonical_intake_key_across_outbox_replays(): void
    {
        $mapping = new SchoolTranscriptTenantMapping($this->school());
        $space = SpaceId::from('default');
        $source = SourceReference::fromArray(['owner' => 'chatom', 'id' => self::MESSAGE, 'channel_id' => 'channel']);
        $keys = [];
        foreach (['school-'.strtoupper(self::SCHOOL), 'school:'.self::SCHOOL] as $i => $raw) {
            $input = new IncomingInput($mapping->parseCanonical($raw), $space, $space, 'event-'.$i,
                'message.created', $source, 1, new IncomingTarget('bot', 'policy-1'));
            self::assertSame('school:'.self::SCHOOL, $input->toArray()['tenant']);
            self::assertSame(self::MESSAGE, $input->toArray()['trigger_key']);
            $keys[] = $input->key();
        }
        self::assertSame($keys[0], $keys[1]);
    }

    /** @return iterable<array{string}> */
    public static function invalidTenants(): iterable
    {
        yield ['school:01920000-0000-7000-8000-000000000099'];
        yield ['school-01920000-0000-7000-8000-000000000099'];
        yield ['school:bad'];
        yield ['school:'.self::SCHOOL."\n"];
        yield ['club:'.self::SCHOOL];
        yield [self::SCHOOL];
    }

    #[DataProvider('invalidTenants')]
    public function test_foreign_or_malformed_tenant_is_rejected_at_intake(string $raw): void
    {
        $this->expectException(InvalidTenantScopeException::class);
        (new SchoolTranscriptTenantMapping($this->school()))->parseCanonical($raw);
    }

    public function test_matches_accepts_only_canonical_keys_in_the_current_school(): void
    {
        $mapping = new SchoolTranscriptTenantMapping($this->school());
        $canonical = 'school:'.self::SCHOOL;
        $context = $this->executionContext('school-'.self::SCHOOL);

        self::assertTrue($mapping->matches($canonical, $context));
        self::assertFalse($mapping->matches(null, $context));
        self::assertFalse($mapping->matches('school-'.self::SCHOOL, $context));
        self::assertFalse($mapping->matches('school:bad', $context));
        self::assertFalse($mapping->matches('school:'.self::MESSAGE, $context));
        self::assertFalse($mapping->matches($canonical, $this->executionContext('school-'.self::MESSAGE)));
        self::assertFalse($mapping->matches($canonical, $this->executionContext('platform')));

        $platform = $this->createStub(TenantContext::class);
        $platform->method('key')->willReturn(TenantKey::platform());
        self::assertFalse((new SchoolTranscriptTenantMapping($platform))->matches($canonical, $context));
    }

    /** @return iterable<string, array{?string}> */
    public static function deniedNativeTenants(): iterable
    {
        yield 'missing' => [null];
        yield 'malformed' => ['school:bad'];
        yield 'foreign' => ['school:'.self::MESSAGE];
        yield 'platform' => ['platform:installation'];
        yield 'legacy' => ['school-'.self::SCHOOL];
    }

    #[DataProvider('deniedNativeTenants')]
    public function test_history_and_events_deny_invalid_scope_before_channel_access(?string $tenant): void
    {
        $native = $this->createStub(NativeContext::class);
        $native->method('current')->willReturn($tenant === null ? null : NativeKey::from($tenant));
        $channels = $this->createMock(ChannelAccess::class);
        $channels->expects(self::never())->method('view');
        $reader = $this->createStub(ViewerMessageReader::class);
        $snapshots = $this->createStub(MessageSnapshotReader::class);
        $sources = new SourceAccess($channels, $reader, $this->createStub(OwnerVisibility::class));
        $policy = new SchoolTranscriptVisibility($channels, $reader, $snapshots,
            new TranscriptProjector($snapshots, $sources), new SchoolTranscriptTenantMapping($this->school()),
            new BridgeScope($this->createStub(SpaceDefinitions::class), $native));
        $space = SpaceId::from('default');
        $channel = ChannelId::from('channel');
        $viewer = ActorRef::of('account', self::SCHOOL);

        self::assertFalse($policy->isMessageVisible($space, $channel, $viewer, MessageId::from(self::MESSAGE)));
        self::assertFalse($policy->isEventVisible($space, $channel, $viewer, 'turn.status', self::MESSAGE.':thinking'));
        self::assertFalse($policy->isEventVisible($space, $channel, $viewer, 'message.hidden', self::MESSAGE));
    }

    #[WithEnvironmentVariable('MESSENGER_CHATOM_BRIDGE_ENABLED', '1')]
    public function test_bridge_config_accepts_numeric_opt_in(): void
    {
        $config = require dirname(__DIR__, 2).'/config/messenger.php';
        self::assertTrue($config['chatom']['bridge_enabled']);
    }

    public function test_bridge_registration_uses_the_cached_flag(): void
    {
        $previous = Container::getInstance();
        $facades = Facade::getFacadeApplication();
        try {
            foreach ([false, true] as $enabled) {
                $app = new Application;
                $app->instance('config_loaded_from_cache', true);
                Facade::setFacadeApplication($app);
                Facade::clearResolvedInstance('config');
                $app->instance('request', Request::create('/'));
                $app->instance('config', new Repository(['messenger' => [
                    'chatom' => ['enabled' => true, 'bridge_enabled' => $enabled],
                ]]));
                $app->register(MessengerServiceProvider::class);
                self::assertSame($enabled, $app->providerIsLoaded(EdufyChatomBridgeServiceProvider::class));
            }
        } finally {
            Facade::clearResolvedInstance('config');
            Facade::setFacadeApplication($facades);
            Container::setInstance($previous);
        }
    }

    public function test_foreign_native_scope_is_rejected_before_selecting_or_writing_routes(): void
    {
        $native = $this->createStub(NativeContext::class);
        $native->method('current')->willReturn(NativeKey::from('school:'.self::MESSAGE));
        $spaces = $this->createStub(SpaceDefinitions::class);
        $selection = $this->createMock(IncomingSelection::class);
        $selection->expects(self::never())->method('targets');
        $transactions = $this->createMock(SpaceTransactions::class);
        $transactions->expects(self::never())->method('connection');
        $routing = new SchoolOutboxSelection($selection, new SchoolTranscriptTenantMapping($this->school()),
            new BridgeScope($spaces, $native), $transactions, $spaces);

        $this->expectException(InvalidTenantScopeException::class);
        $routing->targets(SpaceId::from('default'), $this->message());
    }

    public function test_one_route_owns_the_message_even_during_a_route_change(): void
    {
        $pdo = new PDO('sqlite::memory:');
        AgentRoutesSchema::installOnPdo($pdo);
        $guard = AgentRouteGuard::fromPdo($pdo);
        $native = $this->createStub(NativeContext::class);
        $native->method('current')->willReturn(NativeKey::from('school:'.self::SCHOOL));
        $spaces = $this->createStub(SpaceDefinitions::class);
        $spaces->method('get')->willReturn(new Space('default', tableMap: ['agent_routes' => 'agent_routes']));
        $transactions = $this->createStub(SpaceTransactions::class);
        $transactions->method('connection')->willReturn(new SQLiteConnection($pdo));
        $selection = $this->createStub(IncomingSelection::class);
        $selection->method('targets')->willReturn([new IncomingTarget('bot', 'policy-1')]);
        $routing = new SchoolOutboxSelection($selection, new SchoolTranscriptTenantMapping($this->school()),
            new BridgeScope($spaces, $native), $transactions, $spaces);
        $message = $this->message();
        $account = $message->sender;
        self::assertSame(0, $guard->maxBotHops());
        foreach ([AgentRouteGuard::ROUTE_OUTBOX, AgentRouteGuard::ROUTE_CAPTURE] as $owner) {
            if ($owner === AgentRouteGuard::ROUTE_CAPTURE) {
                $guard->assign('bot', 'channel', $owner);
            }
            $routing->targets(SpaceId::from('default'), $message);
            $keys = [];
            foreach (AgentRouteGuard::ALLOWED_ROUTES as $candidate) {
                $keys[$candidate] = $guard->evaluateTrigger('bot', 'channel', $candidate, 'message.created', self::MESSAGE, $account);
            }
            self::assertSame([$owner => self::MESSAGE], array_filter($keys));
            self::assertSame(IncomingConsumer::triggerKey($message), $keys[$owner]);
            self::assertNull($guard->evaluateTrigger('bot', 'channel', $owner, 'message.edit', self::MESSAGE, $account));
            self::assertNull($guard->evaluateTrigger('bot', 'channel', $owner, 'message.created', self::MESSAGE, ActorRef::of('agentools', 'other')));
            self::assertNull($guard->evaluateTrigger('bot', 'channel', $owner, 'message.created', self::MESSAGE, $account, botHops: 1));
        }
    }

    public function test_registered_cursor_emits_only_valid_status_before_publication_and_advances_over_gaps(): void
    {
        $previous = Container::getInstance();
        try {
            $app = new Application;
            $app->instance('request', Request::create('/'));
            $app->instance('config', new Repository(['messenger' => ['chatom' => ['enabled' => true]]]));
            $app->instance(TenantContext::class, $this->school());
            $native = $this->createStub(NativeContext::class);
            $native->method('current')->willReturn(NativeKey::from('school:'.self::SCHOOL));
            $app->instance(NativeContext::class, $native);
            $app->instance(FileReferenceVisibility::class, $this->createStub(FileReferenceVisibility::class));
            $access = $this->createStub(ChannelAccess::class);
            $access->method('view')->willReturn(true);
            $app->instance(ChannelAccess::class, $access);
            $reader = $this->createStub(ViewerMessageReader::class);
            $reader->method('visibilityOf')->willReturn([self::MESSAGE => MessageReadVisibility::Withheld]);
            $app->instance(ViewerMessageReader::class, $reader);
            $app->instance(MessageSnapshotReader::class, $this->createStub(MessageSnapshotReader::class));
            $spaces = $this->createStub(SpaceDefinitions::class);
            $spaces->method('get')->willReturn(new Space('default', tableMap: ['channel_events' => 'channel_events']));
            $app->instance(SpaceDefinitions::class, $spaces);
            $pdo = new PDO('sqlite::memory:');
            AgentRoutesSchema::installOnPdo($pdo);
            $transactions = $this->createStub(SpaceTransactions::class);
            $transactions->method('connection')->willReturn(new SQLiteConnection($pdo));
            $app->instance(SpaceTransactions::class, $transactions);

            $app->register(EdufyChatomBridgeServiceProvider::class);
            self::assertInstanceOf(SchoolTranscriptTenantMapping::class, $app->make(TenantMapping::class));
            self::assertInstanceOf(TranscriptOwnerVisibility::class, $app->make(OwnerVisibility::class));
            self::assertSame(ChatomHistorySource::class, $app->getAlias(HistorySource::class));
            self::assertTrue($app->bound(TextResponsePublisher::class));
            self::assertTrue($app->bound(AgentRouteGuard::class));

            $cursor = $app->make(ChannelEventCursor::class);
            $cursor->appendTurnStatus('channel', 2, self::MESSAGE, 'thinking');
            $cursor->append('channel', 5, 'turn.status', 'draft text:thinking');
            $cursor->append('channel', 6, 'message.created', self::MESSAGE);
            $cursor->append('channel', 8, 'turn.status', self::MESSAGE.':partial_text');
            $batch = $app->make(ChannelEventCursor::class)->poll(SpaceId::from('default'), ChannelId::from('channel'),
                ActorRef::of('account', self::SCHOOL));
            self::assertSame(['turn.status', 'cursor'], array_column($batch['events'], 'event'));
            self::assertSame(self::MESSAGE.':thinking', $batch['events'][0]['data']['payload_ref']);
            self::assertSame('8', $batch['last_event_id']);
            self::assertFalse($batch['requires_reload']);

            $cursor->append('channel', 11, 'message.hidden', self::MESSAGE);
            $resumed = $cursor->poll(SpaceId::from('default'), ChannelId::from('channel'),
                ActorRef::of('account', self::SCHOOL), $batch['last_event_id']);
            self::assertSame(['message.hidden'], array_column($resumed['events'], 'event'));
            self::assertSame('11', $resumed['last_event_id']);
        } finally {
            Container::setInstance($previous);
        }
    }

    private function executionContext(string $id): ExecutionContext
    {
        $tenant = new TenantId($id);
        $host = $this->createStub(HostAuthorization::class);
        $host->method('authorize')->willReturn(new HostIdentity(
            $tenant, new Ref($tenant, 'actor'), null, new Ref($tenant, 'grant'), 'policy-1',
        ));

        return ExecutionContext::fromHost($host, new SessionId($tenant, 'session'), 'chatom.intake',
            new Correlation('trace', 'request'));
    }

    private function message(): MessageSnapshot
    {
        $now = new DateTimeImmutable;

        return new MessageSnapshot(MessageId::from(self::MESSAGE), ChannelId::from('channel'), ActorRef::of('account', 'student'),
            MessageType::Regular, MessageStatus::Sent, MessageDocument::fromPlainText('question'), 'question',
            false, null, null, null, 1, 1, $now, $now, null);
    }

    private function school(): TenantContext
    {
        $context = $this->createStub(TenantContext::class);
        $context->method('key')->willReturn(new TenantKey('school', self::SCHOOL));

        return $context;
    }
}
