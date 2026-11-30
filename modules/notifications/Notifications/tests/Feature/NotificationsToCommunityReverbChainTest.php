<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use DateTimeImmutable;
use Edufy\Kernel\Events\EventEnvelopeData;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Tests\Feature\ReverbRealtimeFixture;
use Notifications\Application\Consumers\SweepPendingRealtimeDeliveryIntents;
use Notifications\Application\Ports\Community\RealtimeAlertPort;
use Notifications\Infrastructure\Clients\Community\HttpRealtimeAlertClient;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\Process\Process;

final class NotificationsToCommunityReverbChainTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const TABLE = 'ntf_realtime_delivery_intents';

    private const TENANT = 'platform:installation';

    private ReverbRealtimeFixture $reverb;

    private Process $owner;

    private string $ownerAddress;

    private string $community;

    private string $storage;

    private ?string $fixtureStorage = null;

    private string $wireSecret;

    private string $router;

    private bool $createdSchema = false;

    private int $wireCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The standard module runner already owns and guards a disposable PG database. Keep the two owners in
        // separate schemas and processes, each booting its own providers and real wire handlers.
        $root = dirname(base_path(), 2);
        require_once $root.'/modules/community/Messenger/tests/Feature/ReverbRealtimeAndChannelAuthTest.php';
        $this->community = $root.'/apps/community';
        $this->fixtureStorage = ReverbRealtimeFixture::storage($this->community);
        $this->storage = TestResourceGuard::storageRoot();
        DB::statement('CREATE SCHEMA community');
        $this->createdSchema = true;
        $this->reverb = new ReverbRealtimeFixture($this->community);
        $this->reverb->start();
        $this->ownerAddress = ReverbRealtimeFixture::address();
        $this->wireSecret = bin2hex(random_bytes(24));
        $this->router = $this->storage.'/p82-community-router.php';
        file_put_contents($this->router, $this->fixtureRouter());
        $this->startCommunity();
    }

    protected function tearDown(): void
    {
        if (isset($this->owner)) {
            $this->owner->stop(1);
        }
        if (isset($this->reverb)) {
            $this->reverb->stop();
        }
        if ($this->createdSchema) {
            DB::statement('DROP SCHEMA community CASCADE');
        }
        if ($this->fixtureStorage !== null) {
            (new Filesystem)->deleteDirectory($this->fixtureStorage);
        }

        parent::tearDown();
    }

    public function test_both_commit_boundaries_recover_and_one_billing_event_fans_out_to_two_recipients(): void
    {
        $first = CallContext::uuid();
        $second = CallContext::uuid();
        $customer = CallContext::uuid();
        $balance = $this->event('billing.balance.low', 2, ['account_ref' => CallContext::uuid(), 'recipient_ids' => [$first, $second, $first]]);
        $order = $this->event('commerce.order.paid', 1, ['order_id' => CallContext::uuid(), 'customer_ref' => 'customer:user:'.$customer]);
        $subscription = $this->event('commerce.subscription.changed', 1, ['subscription_ref' => CallContext::uuid(), 'customer_ref' => 'customer:user:'.$customer]);
        foreach ([$balance, $order, $subscription, $balance] as $event) {
            $this->consume($event);
        }

        self::assertSame(0, $this->wireCalls);
        self::assertSame(4, DB::table(self::TABLE)->where('status', 'pending')->count());
        self::assertSame(0, $this->ownerProbe('intents')['pending']);
        $this->owner->stop(1);
        $this->startCommunity();

        // Only the scheduled sweep is invoked after intake. No job dispatch or afterCommit callback is needed.
        $port = $this->port();
        self::assertSame(4, (new SweepPendingRealtimeDeliveryIntents($port))->sweep());
        self::assertSame(4, $this->wireCalls);
        self::assertSame(4, DB::table(self::TABLE)->where('status', 'delivered')->count());
        self::assertSame(4, $this->ownerProbe('intents')['pending']);

        // Community acknowledges while every Reverb intent is still pending. Restart its HTTP process before publishing.
        $this->owner->stop(1);
        $this->startCommunity();
        [$peerA, $channelA] = $this->subscribe($first);
        [$peerB, $channelB] = $this->subscribe($second);
        [$peerCustomer, $customerChannel] = $this->subscribe($customer);
        self::assertSame(['published' => 4], $this->ownerProbe('sweep'));
        $deliveryA = $peerA->expect('edufy.alert', $channelA);
        $deliveryB = $peerB->expect('edufy.alert', $channelB);
        self::assertSame($balance->eventId, $deliveryA['source_event_id']);
        self::assertSame($balance->eventId, $deliveryB['source_event_id']);
        self::assertNotSame($deliveryA['delivery_intent_id'], $deliveryB['delivery_intent_id']);
        self::assertEqualsCanonicalizing([$order->eventId, $subscription->eventId], [
            $peerCustomer->expect('edufy.alert', $customerChannel)['source_event_id'],
            $peerCustomer->expect('edufy.alert', $customerChannel)['source_event_id'],
        ]);

        foreach (DB::table(self::TABLE)->where('source_event_id', $balance->eventId)->get() as $intent) {
            $port->publish($intent->id, $intent->source_event_id, $intent->recipient_id, $intent->tenant_key,
                json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR));
        }
        self::assertSame(['published' => 0], $this->ownerProbe('sweep'));
        self::assertSame(2, $this->ownerProbe('intents')['balance']);
    }

    public function test_503_retries_after_backoff_and_s13_refuses_wire_under_sql_locks(): void
    {
        $recipient = CallContext::uuid();
        $event = $this->event('billing.balance.low', 2, ['account_ref' => CallContext::uuid(), 'recipient_ids' => [$recipient]]);
        $this->consume($event);
        $port = $this->port();
        $intent = DB::table(self::TABLE)->sole();

        try {
            DB::transaction(fn () => $port->publish($intent->id, $event->eventId, $recipient, self::TENANT,
                ['event_name' => $event->name, 'entity_ref' => $event->payload['account_ref']]));
            self::fail('S13 must refuse wire delivery under an open SQL transaction.');
        } catch (LogicException $exception) {
            self::assertSame('Realtime delivery requires a committed intent.', $exception->getMessage());
        }
        self::assertSame(0, $this->wireCalls);

        $sweep = new SweepPendingRealtimeDeliveryIntents($port);
        touch($this->storage.'/p82-community-503');
        self::assertSame(0, $sweep->sweep());
        self::assertGreaterThan(0, $this->wireCalls);
        $pending = DB::table(self::TABLE)->sole();
        self::assertSame('pending', $pending->status);
        self::assertSame(1, $pending->attempts);
        self::assertNull($pending->lease_token);
        self::assertGreaterThan(now()->getTimestamp(), strtotime($pending->next_attempt_at));
        $after503 = $this->wireCalls;
        $this->travel(1)->seconds();
        self::assertSame(0, $sweep->sweep());
        self::assertSame($after503, $this->wireCalls);

        unlink($this->storage.'/p82-community-503');
        $this->travel(3)->seconds();
        // An expired lease can also be reclaimed after a dispatcher dies before making the request.
        DB::table(self::TABLE)->where('id', $intent->id)->update([
            'status' => 'leased', 'lease_token' => CallContext::uuid(), 'lease_until' => now()->subSecond(),
        ]);
        self::assertSame(1, $sweep->sweep());
        self::assertSame('delivered', DB::table(self::TABLE)->value('status'));

        [$peer, $channel] = $this->subscribe($recipient);
        self::assertSame(['published' => 1], $this->ownerProbe('sweep'));
        self::assertSame($intent->id, $peer->expect('edufy.alert', $channel)['delivery_intent_id']);
        self::assertSame(['published' => 0], $this->ownerProbe('sweep'));
    }

    private function consume(EventEnvelopeData $event): void
    {
        $registry = app(EventRegistry::class);
        self::assertContains('notify.route_event', $registry->definition($event->name, $event->schemaVersion)['subscribers']);
        $subscriber = $registry->subscriber('notify.route_event');
        DB::transaction(fn () => $subscriber($event));
    }

    private function event(string $name, int $version, array $payload): EventEnvelopeData
    {
        return new EventEnvelopeData(CallContext::uuid(), $name, $version, new DateTimeImmutable, null,
            ['type' => 'system', 'id' => null], $payload);
    }

    private function port(): RealtimeAlertPort
    {
        $stack = HandlerStack::create();
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            self::assertSame(0, DB::transactionLevel());
            $this->wireCalls++;

            return $request;
        }));
        $client = new WireClient(new ContractCatalog(dirname(base_path(), 2).'/contracts'),
            new OwnerEndpoint('notifications', 'community', 'http://'.$this->ownerAddress, $this->wireSecret, testing: true),
            budgets: ['connect' => 0.3, 'default' => 2], http: new Client(['handler' => $stack]));

        return new HttpRealtimeAlertClient(static fn () => $client);
    }

    private function subscribe(string $recipient): array
    {
        $peer = $this->reverb->connect();
        $channel = 'private-edufy.alerts.'.self::TENANT.'.'.$recipient;
        // E2E-15 independently covers Identity and the authorize-channel endpoint.
        $peer->subscribe($channel, ['auth' => $this->reverb->signature($peer->id.':'.$channel)]);

        return [$peer, $channel];
    }

    private function startCommunity(): void
    {
        $this->owner = new Process([PHP_BINARY, '-S', $this->ownerAddress, $this->router], $this->community, [
            'EDUFY_TEST_APP' => $this->community,
            'EDUFY_TEST_DATABASE' => 'guarded',
            'EDUFY_TEST_PROVIDERS' => false,
            'DB_SCHEMA' => 'community',
            'P82_STORAGE' => $this->storage,
            'P82_CREDENTIAL_HASH' => hash('sha256', $this->wireSecret),
            'P82_BROADCAST_CONFIG' => json_encode($this->reverb->broadcastConfig(), JSON_THROW_ON_ERROR),
            'PHP_CLI_SERVER_WORKERS' => false,
        ]);
        $this->owner->setTimeout(null);
        $this->owner->start();
        ReverbRealtimeFixture::waitFor($this->owner, $this->ownerAddress);
        self::assertSame(['ready' => true], $this->ownerProbe('prepare'));
    }

    private function ownerProbe(string $path): array
    {
        $reply = (new Client(['timeout' => 5]))->get('http://'.$this->ownerAddress.'/__p82/'.$path);

        return json_decode((string) $reply->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function fixtureRouter(): string
    {
        return <<<'PHP_ROUTER'
            <?php

            require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
            $app = \Edufy\Testing\ServiceWorker::boot();
            config(json_decode(getenv('P82_BROADCAST_CONFIG'), true, flags: JSON_THROW_ON_ERROR));
            config(['community.wire.credentials' => [[
                'caller' => 'notifications', 'sha256' => getenv('P82_CREDENTIAL_HASH'),
                'operations' => ['community.realtime.publish_alert'], 'testing' => true,
            ]]]);

            $request = \Illuminate\Http\Request::capture();
            $table = 'msg_realtime_publish_intents';
            $db = \Illuminate\Support\Facades\DB::connection();
            if ($request->getPathInfo() === '/__p82/prepare') {
                if (! $db->getSchemaBuilder()->hasTable($table)) {
                    $migration = require dirname(base_path(), 2).'/modules/community/Messenger/database/migrations/2026_12_10_000210_create_msg_realtime_publish_intents_table.php';
                    $migration->up();
                }
                response()->json(['ready' => true])->send();
            } elseif ($request->getPathInfo() === '/__p82/intents') {
                response()->json([
                    'pending' => $db->table($table)->where('status', 'pending')->count(),
                    'balance' => $db->table($table)->where('payload->event_name', 'billing.balance.low')->count(),
                ])->send();
            } elseif ($request->getPathInfo() === '/__p82/sweep') {
                response()->json(['published' => $app->make(\Messenger\Application\Realtime\SweepRealtimePublishIntents::class)->sweep()])->send();
            } elseif (is_file(getenv('P82_STORAGE').'/p82-community-503')) {
                $body = $request->json()->all();
                response()->json([
                    'code' => 'unavailable', 'operation_id' => $body['operation_id'], 'correlation_id' => $body['correlation_id'],
                    'retryable' => true, 'outcome' => 'not_applied', 'details' => [],
                ], 503)->send();
            } else {
                $app->handleRequest($request);
            }
            PHP_ROUTER;
    }
}
