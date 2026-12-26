<?php

declare(strict_types=1);

namespace Messenger\Tests\Feature;

use Chatom\Actors\Data\ActorRef;
use Chatom\Channels\Contracts\Channels;
use Chatom\Channels\Data\CreateChannel;
use Chatom\ChatManager;
use Chatom\Realtime\Contracts\ChannelNamer;
use Chatom\Spaces\Data\SpaceId;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Runtime\Auth\PrincipalDirectory;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\AdmitsFixtureCapabilities;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\PrincipalClient;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Server\WireKernel;
use Edufy\Wire\Server\WireResponse;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Redis\Connectors\PhpRedisConnector;
use Illuminate\Support\Facades\DB;
use Messenger\Application\Realtime\RealtimeAlertPublisher;
use Messenger\Application\Realtime\SweepRealtimePublishIntents;
use Messenger\Contracts\ChannelKind;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Chatom\HttpPrincipalDirectory;
use Messenger\Infrastructure\Chatom\MessengerChatomServiceProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Social\SocialServiceProvider;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 5).'/tools/testing/AdmitsFixtureCapabilities.php';

final class ReverbRealtimeAndChannelAuthTest extends ServiceTestCase
{
    use AdmitsFixtureCapabilities;
    use CommittedDatabase;

    private const TENANT = 'platform:installation';

    private ReverbRealtimeFixture $reverb;

    private string $actor;

    private string $outsider;

    private string $wireSecret;

    private int $identityCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The application suite boots Messenger alone. Social owns the shared community Wire registry.
        if (! $this->app->bound(WireKernel::class)) {
            $this->app->register(SocialServiceProvider::class);
        }
        $this->admitFixtureCapabilities('community.application.messengerevents.publish');
        config(['messenger.driver' => 'chatom', 'messenger.chatom.enabled' => true]);
        $this->app->register(MessengerChatomServiceProvider::class);
        $this->actor = CallContext::uuid();
        $this->outsider = CallContext::uuid();
        $this->wireSecret = bin2hex(random_bytes(24));
        config(['community.wire.credentials' => array_map(fn (string $caller, string $op): array => [
            'caller' => $caller, 'sha256' => hash('sha256', $this->wireSecret.$caller), 'testing' => true,
            'operations' => ['community.realtime.'.$op],
        ], ['student', 'notifications'], ['authorize_channel', 'publish_alert'])]);

        $transport = $this->createIdentityTransport();
        $client = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('community', 'identity', 'http://127.0.0.1:9', str_repeat('i', 32), testing: true),
            http: new Client(['handler' => $transport]));
        $this->app->instance(PrincipalDirectory::class, new HttpPrincipalDirectory(new PrincipalClient($client), $client));
    }

    protected function tearDown(): void
    {
        if (isset($this->reverb)) {
            $this->reverb->stop();
        }

        parent::tearDown();
    }

    public function test_e2e15_subscription_and_echo_broadcast_use_the_same_canonical_channels(): void
    {
        $this->reverb = new ReverbRealtimeFixture(base_path());
        $gateway = $this->reverb->start();
        $this->reverb->configure($gateway);
        // Provision membership before enabling live Echo publication.
        [$default, $forum, $names] = app(TenantContext::class)->runFor(TenantKey::platform(), function (): array {
            $actor = ActorRef::of('account', $this->actor);
            $default = app(Channels::class)->create(new CreateChannel('edufy_group', $actor, SpaceId::from('default')))->id;
            ChannelMeta::query()->create(['school_id' => null, 'chatom_channel_ref' => $default->value, 'kind' => ChannelKind::Group]);
            $forum = app(Channels::class)->create(new CreateChannel('forum_topic', $actor, SpaceId::from('forum')))->id;
            $namer = app(ChannelNamer::class);

            return [$default, $forum, [
                'private-'.$namer->channel(SpaceId::from('default'), $default->value),
                'private-'.$namer->channel(SpaceId::from('forum'), $forum->value),
                'private-'.$namer->user($actor),
                'private-edufy.alerts.'.self::TENANT.'.'.$this->actor,
                'presence-'.$namer->presence(SpaceId::from('forum'), $forum->value),
            ]];
        });
        self::assertStringContainsString('chatom.tenant.'.self::TENANT.'.chatom.space.forum.channel.', $names[1]);

        $peer = $this->reverb->connect();
        foreach ($names as $channel) {
            $response = $this->authorize($peer->id, $channel);
            self::assertSame(200, $response->status, json_encode($response->body));
            $result = $response->body['data']->result;
            $signed = $peer->id.':'.$channel.(isset($result['channel_data']) ? ':'.$result['channel_data'] : '');
            self::assertSame($this->reverb->signature($signed), $result['auth']);
            $peer->subscribe($channel, $result);
        }
        self::assertSame(count($names), $this->identityCalls);

        config(['broadcasting.default' => 'reverb']);
        app(TenantContext::class)->runFor(TenantKey::platform(), function () use ($default, $forum): void {
            self::assertSame('echo', config('chatom.drivers.broadcast'));
            $driver = app(ChatManager::class)->broadcastDriver();
            $driver->toChannel(SpaceId::from('default'), $default->value, 'chatom.default', ['ref' => $default->value]);
            $driver->toChannel(SpaceId::from('forum'), $forum->value, 'chatom.forum', ['ref' => $forum->value]);
            $driver->toUser(ActorRef::of('account', $this->actor), 'chatom.actor', ['ref' => $this->actor]);
            $driver->toPresence(SpaceId::from('forum'), $forum->value, 'chatom.presence', ['ref' => $forum->value]);
        });
        foreach ([0 => 'chatom.default', 1 => 'chatom.forum', 2 => 'chatom.actor', 4 => 'chatom.presence'] as $index => $event) {
            $peer->expect($event, $names[$index]);
        }

        $intent = $this->alert();
        self::assertSame(200, $this->wire('publish-alert', $intent)->status);
        self::assertSame('pending', DB::table('msg_realtime_publish_intents')->where('delivery_intent_id', $intent['delivery_intent_id'])->value('status'));
        self::assertSame(1, app(SweepRealtimePublishIntents::class)->sweep());
        self::assertSame($intent['delivery_intent_id'], $peer->expect('edufy.alert', $names[3])['delivery_intent_id']);
        self::assertSame(200, $this->wire('publish-alert', $intent)->status);
        $samePair = $intent;
        $samePair['delivery_intent_id'] = CallContext::uuid();
        $replay = $this->wire('publish-alert', $samePair);
        self::assertSame(200, $replay->status);
        self::assertSame($intent['delivery_intent_id'], $replay->body['data']->result['delivery_intent_id']);
        $changedRecipient = $intent;
        $changedRecipient['recipient_id'] = $this->outsider;
        self::assertSame(409, $this->wire('publish-alert', $changedRecipient)->status);
        self::assertSame(0, app(SweepRealtimePublishIntents::class)->sweep());
    }

    public function test_wrong_tenants_actors_spaces_and_inactive_members_are_denied(): void
    {
        $tenant = self::TENANT;
        $channel = app(TenantContext::class)->runFor(TenantKey::platform(), function (): string {
            $actor = ActorRef::of('account', $this->actor);
            $id = app(Channels::class)->create(new CreateChannel('edufy_group', $actor, SpaceId::from('default')))->id;
            ChannelMeta::query()->create(['school_id' => null, 'chatom_channel_ref' => $id->value, 'kind' => ChannelKind::Group]);

            return $id->value;
        });
        $base = "private-chatom.tenant.{$tenant}.chatom.";
        $school = 'school:'.CallContext::uuid();
        self::assertSame(403, $this->authorize('1.2', $base.'channel.'.$channel, tenant: $school)->status);
        self::assertSame(403, $this->authorize('1.2', 'private-edufy.alerts.'.$school.'.'.$this->actor)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'user:'.$this->outsider)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'user.account:'.$this->outsider)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'user.teacher:'.$this->actor)->status);
        self::assertSame(403, $this->authorize('1.2', 'private-edufy.alerts.'.$tenant.'.'.$this->outsider)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'space.foreign.channel.'.$channel)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'space.forum.channel.'.$channel)->status);
        self::assertSame(403, $this->authorize('1.2', $base.'channel.'.$channel, 'outside-actor')->status);
        self::assertSame(403, $this->authorize('1.2', $base.'channel.'.$channel, 'wrong-audience')->status);
    }

    public function test_accepted_publication_is_not_repeated_after_a_lost_reply_or_worker_crash(): void
    {
        $this->reverb = new ReverbRealtimeFixture(base_path());
        $this->reverb->configure($this->reverb->start());
        $peer = $this->reverb->connect();
        $channel = 'private-edufy.alerts.'.self::TENANT.'.'.$this->actor;
        $peer->subscribe($channel, ['auth' => $this->reverb->signature($peer->id.':'.$channel)]);
        $publisher = app(RealtimeAlertPublisher::class);
        $table = 'msg_realtime_publish_intents';

        $lostReply = $this->alert();
        self::assertSame(200, $this->wire('publish-alert', $lostReply)->status);
        $unknownOutcome = new class($publisher) implements RealtimeAlertPublisher
        {
            public function __construct(private readonly RealtimeAlertPublisher $publisher) {}

            public function publish(string $deliveryId, string $channel, array $alert): void
            {
                $this->publisher->publish($deliveryId, $channel, $alert);
                throw new RuntimeException('Publication was accepted but the worker lost the reply.');
            }
        };
        self::assertSame(0, (new SweepRealtimePublishIntents($unknownOutcome))->sweep());
        self::assertSame($lostReply['delivery_intent_id'], $peer->expect('edufy.alert', $channel)['delivery_intent_id']);
        $clusterMessage = $this->reverb->receivedAlertMessages();
        self::assertStringContainsString($lostReply['delivery_intent_id'], $clusterMessage);
        self::assertStringNotContainsString(config('broadcasting.connections.reverb.secret'), $clusterMessage);
        self::assertSame('pending', DB::table($table)->where('delivery_intent_id', $lostReply['delivery_intent_id'])->value('status'));
        $redis = (new PhpRedisConnector)->connect(config('reverb.servers.reverb.scaling.server'), []);
        $receipt = 'edufy:community:reverb:delivery:'.$lostReply['delivery_intent_id'];
        $ttl = $redis->ttl($receipt);
        self::assertGreaterThan(3600, $ttl);
        self::assertLessThanOrEqual(604800, $ttl);
        // Replay a receipt created by the previous publisher, which had no expiry.
        self::assertSame(1, (int) $redis->persist($receipt));
        $this->travel(3)->seconds();

        $crashed = $this->alert();
        self::assertSame(200, $this->wire('publish-alert', $crashed)->status);
        DB::table($table)->where('delivery_intent_id', $crashed['delivery_intent_id'])->update([
            'status' => 'leased', 'lease_token' => CallContext::uuid(), 'lease_until' => now()->subSecond(),
        ]);
        // The send is complete and the worker dies before its SQL update.
        $publisher->publish($crashed['delivery_intent_id'], $channel, [
            'delivery_intent_id' => $crashed['delivery_intent_id'], 'source_event_id' => $crashed['source_event_id'],
        ] + $crashed['alert']);
        self::assertSame($crashed['delivery_intent_id'], $peer->expect('edufy.alert', $channel)['delivery_intent_id']);
        self::assertSame(2, app(SweepRealtimePublishIntents::class)->sweep());
        self::assertSame(2, DB::table($table)->where('status', 'published')->count());
        $ttl = $redis->ttl($receipt);
        self::assertGreaterThan(3600, $ttl);
        self::assertLessThanOrEqual(604800, $ttl);

        // A later publication on the same stream must arrive immediately after the two accepted frames.
        $next = $this->alert();
        self::assertSame(200, $this->wire('publish-alert', $next)->status);
        self::assertSame(1, app(SweepRealtimePublishIntents::class)->sweep());
        self::assertSame($next['delivery_intent_id'], $peer->expect('edufy.alert', $channel)['delivery_intent_id']);
    }

    public function test_publish_rejects_personal_data_and_oversized_ref_payloads(): void
    {
        $intent = $this->alert();
        $intent['alert']['child_name'] = 'Example Name';
        self::assertSame(422, $this->wire('publish-alert', $intent)->status);

        $intent = $this->alert();
        $intent['alert']['entity_ref'] = str_repeat('x', 8193);
        self::assertSame(422, $this->wire('publish-alert', $intent)->status);
        self::assertSame(0, DB::table('msg_realtime_publish_intents')->count());
    }

    private function createIdentityTransport(): MockHandler
    {
        $handler = function (RequestInterface $request): Response {
            $this->identityCalls++;
            self::assertSame(0, DB::transactionLevel());
            self::assertSame('/internal/v1/principals/validate', $request->getUri()->getPath());
            $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('community', $body['payload']['audience']);
            if ($body['actor_credential'] === 'wrong-audience') {
                return new Response(403, [], json_encode([
                    'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                    'code' => 'forbidden', 'outcome' => 'not_applied', 'retryable' => false, 'details' => [],
                ], JSON_THROW_ON_ERROR));
            }

            return new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'operation_id' => $body['operation_id'], 'status' => 'done', 'revision' => null, 'data' => ['result' => [
                    'account_id' => $body['actor_credential'] === 'outside-actor' ? $this->outsider : $this->actor,
                    'session_revision' => 1, 'principal_revision' => 1, 'expires_at' => now()->addMinute()->toAtomString(),
                ]],
            ], JSON_THROW_ON_ERROR));
        };

        return new MockHandler(array_fill(0, 20, $handler));
    }

    private function alert(): array
    {
        return [
            'delivery_intent_id' => CallContext::uuid(), 'source_event_id' => CallContext::uuid(),
            'recipient_id' => $this->actor, 'tenant_key' => self::TENANT,
            'alert' => ['event_name' => 'billing.balance.low', 'entity_ref' => CallContext::uuid()],
        ];
    }

    private function authorize(string $socket, string $channel, string $credential = 'community-actor', string $tenant = self::TENANT): WireResponse
    {
        return $this->wire('authorize-channel', ['tenant_key' => $tenant, 'socket_id' => $socket, 'channel_name' => $channel], $credential);
    }

    private function wire(string $action, array $payload, ?string $credential = null): WireResponse
    {
        $context = new CallContext($payload['delivery_intent_id'] ?? CallContext::uuid(), CallContext::uuid(),
            ['type' => 'platform', 'owner' => 'community', 'id' => null, 'purpose' => 'realtime'], actorCredential: $credential);

        return app(WireKernel::class)->handle('POST', '/internal/v1/realtime/'.$action,
            ['authorization' => 'Bearer '.$this->wireSecret.($credential === null ? 'notifications' : 'student')],
            json_encode($context->envelope($payload, $credential === null), JSON_THROW_ON_ERROR));
    }
}

/** Real Reverb process and minimal RFC 6455 client for the realtime tests. */
final class ReverbRealtimeFixture
{
    private Process $process;

    private string $address;

    private const ORIGIN = 'student.example.test';

    private const APP_ID = 'edufy-reverb-test-application';

    private const APP_KEY = 'edufy-reverb-test-key';

    private const SECRET = 'reverb-test-only-signing-secret';

    public function __construct(private readonly string $community) {}

    public function start(): string
    {
        $this->address = self::address();
        $config = $this->broadcastConfig();
        $bootstrap = <<<'PHP_WORKER'
            require $argv[1].'/vendor/autoload.php';
            $app = \Edufy\Testing\ServiceWorker::boot();
            config(json_decode($argv[3], true, flags: JSON_THROW_ON_ERROR));
            $app->make(\Laravel\Reverb\ServerProviderManager::class)->forgetDrivers()->register();
            $app->afterResolving(\Laravel\Reverb\Servers\Reverb\Contracts\PubSubIncomingMessageHandler::class, static function ($handler) {
                $handler->listen('message', static function (array $event) {
                    if (($event['payload']['event'] ?? null) === 'edufy.alert') {
                        fwrite(STDOUT, json_encode($event, JSON_THROW_ON_ERROR).PHP_EOL);
                    }
                });
            });
            $app->make(\Illuminate\Contracts\Console\Kernel::class)->call('reverb:start', [
                '--host' => '127.0.0.1', '--port' => $argv[2], '--no-interaction' => true,
            ]);
            PHP_WORKER;
        $port = substr(strrchr($this->address, ':'), 1);
        $this->process = new Process([PHP_BINARY, '-r', $bootstrap, $this->community, $port, json_encode($config, JSON_THROW_ON_ERROR)],
            $this->community, ['EDUFY_TEST_APP' => $this->community, 'EDUFY_TEST_DATABASE' => 'none', 'EDUFY_TEST_PROVIDERS' => false]);
        $this->process->setTimeout(null);
        $this->process->start();
        self::waitFor($this->process, $this->address);
        $redis = (new PhpRedisConnector)->connect($config['reverb.servers.reverb.scaling']['server'], []);
        $channel = $config['reverb.servers.reverb.scaling']['channel'];
        for ($i = 0; $i < 100 && $this->process->isRunning(); $i++) {
            [$subscribedChannel, $subscribers] = $redis->rawCommand('PUBSUB', 'NUMSUB', $channel);
            if ($subscribedChannel === $channel && $subscribers > 0) {
                return $this->address;
            }
            usleep(50_000);
        }

        throw new RuntimeException('Realtime fixture did not subscribe to the run-owned Redis channel.');
    }

    public function configure(string $address): void
    {
        $this->address = $address;
        config($this->broadcastConfig());
    }

    public function broadcastConfig(): array
    {
        $redis = getenv('TEST_REVERB_REDIS_HOST');
        if (! in_array($redis, ['redis', '127.0.0.1'], true)) {
            throw new RuntimeException('The realtime fixture requires a disposable Redis server.');
        }

        return [
            'broadcasting.connections.reverb.app_id' => self::APP_ID,
            'broadcasting.connections.reverb.key' => self::APP_KEY,
            'broadcasting.connections.reverb.secret' => self::SECRET,
            'broadcasting.connections.reverb.options' => [
                'host' => '127.0.0.1', 'port' => (int) substr(strrchr($this->address, ':'), 1),
                'scheme' => 'http', 'useTLS' => false, 'timeout' => 2,
            ],
            'reverb.apps.apps' => [[
                'app_id' => self::APP_ID, 'key' => self::APP_KEY, 'secret' => self::SECRET,
                'options' => [], 'allowed_origins' => [self::ORIGIN], 'ping_interval' => 60,
                'activity_timeout' => 30, 'max_message_size' => 8192,
            ]],
            'reverb.servers.reverb.scaling' => [
                'enabled' => true,
                'channel' => 'edufy.test.'.TestResourceGuard::runId().'.'.$this->address,
                'server' => ['host' => gethostbyname($redis), 'port' => (int) (getenv('TEST_REVERB_REDIS_PORT') ?: 6379), 'timeout' => 2],
            ],
        ];
    }

    public function signature(string $data): string
    {
        return self::APP_KEY.':'.hash_hmac('sha256', $data, self::SECRET);
    }

    public function receivedAlertMessages(): string
    {
        return $this->process->getOutput();
    }

    public function connect(): ReverbRealtimeSocket
    {
        return new ReverbRealtimeSocket($this->address, self::APP_KEY, self::ORIGIN);
    }

    public function stop(): void
    {
        if (isset($this->process)) {
            $this->process->stop(1);
        }
    }

    public static function address(): string
    {
        $listener = stream_socket_server('tcp://127.0.0.1:0');
        if ($listener === false) {
            throw new RuntimeException('Cannot reserve a loopback port.');
        }
        $address = stream_socket_get_name($listener, false);
        fclose($listener);

        return $address;
    }

    public static function waitFor(Process $process, string $address): void
    {
        for ($i = 0; $i < 100 && $process->isRunning(); $i++) {
            $socket = @stream_socket_client('tcp://'.$address, timeout: 0.05);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }

        throw new RuntimeException('Realtime fixture did not listen: '.$process->getErrorOutput().$process->getOutput());
    }
}

final class ReverbRealtimeSocket
{
    public readonly string $id;

    /** @var resource */
    private $stream;

    public function __construct(string $address, string $key, string $origin)
    {
        $keyValue = base64_encode(random_bytes(16));
        $stream = stream_socket_client('tcp://'.$address, timeout: 4);
        if ($stream === false) {
            throw new RuntimeException('Cannot connect to Reverb.');
        }
        $this->stream = $stream;
        stream_set_timeout($stream, 4);
        fwrite($stream, "GET /app/{$key}?protocol=7&client=js&version=8.4.0 HTTP/1.1\r\nHost: {$address}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: {$keyValue}\r\nSec-WebSocket-Version: 13\r\nOrigin: https://{$origin}\r\n\r\n");
        if (! str_contains(fgets($stream) ?: '', '101 Switching Protocols')) {
            throw new RuntimeException('Reverb refused the WebSocket upgrade.');
        }
        do {
            $header = fgets($stream);
        } while ($header !== false && $header !== "\r\n");
        $this->id = $this->expect('pusher:connection_established')['socket_id'];
    }

    public function subscribe(string $channel, array $auth): void
    {
        $json = json_encode(['event' => 'pusher:subscribe', 'data' => ['channel' => $channel] + $auth], JSON_THROW_ON_ERROR);
        $mask = random_bytes(4);
        $length = strlen($json);
        $size = $length < 126 ? chr(0x80 | $length) : chr(0x80 | 126).pack('n', $length);
        $masked = $json ^ substr(str_repeat($mask, (int) ceil($length / 4)), 0, $length);
        fwrite($this->stream, chr(0x81).$size.$mask.$masked);
        // A scaled Reverb presence subscription gathers cluster data for up to ten seconds.
        if (str_starts_with($channel, 'presence-')) {
            stream_set_timeout($this->stream, 12);
        }
        try {
            $this->expect('pusher_internal:subscription_succeeded', $channel);
        } finally {
            stream_set_timeout($this->stream, 4);
        }
    }

    public function expect(string $name, ?string $channel = null): array
    {
        $header = $this->read(2);
        $length = ord($header[1]) & 127;
        if ($length === 126) {
            $length = unpack('n', $this->read(2))[1];
        }
        $event = json_decode($this->read($length), true, flags: JSON_THROW_ON_ERROR);
        if ($event['event'] !== $name || ($channel !== null && ($event['channel'] ?? null) !== $channel)) {
            throw new RuntimeException('Unexpected Reverb frame: '.($event['event'] ?? '[unknown]'));
        }

        return is_string($event['data']) ? json_decode($event['data'], true, flags: JSON_THROW_ON_ERROR) : $event['data'];
    }

    private function read(int $bytes): string
    {
        $buffer = '';
        while (strlen($buffer) < $bytes) {
            $chunk = fread($this->stream, $bytes - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('Missing Reverb bytes.');
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
