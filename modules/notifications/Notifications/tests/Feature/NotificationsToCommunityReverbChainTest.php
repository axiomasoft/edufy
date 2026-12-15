<?php

declare(strict_types=1);

namespace Notifications\Tests\Feature;

use Edufy\Outbox\Relay;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Testing\TestResourceGuard;
use Edufy\Tools\Testing\OwnerApplications;
use Edufy\Wire\Client\CallContext;
use Edufy\Wire\Client\OwnerEndpoint;
use Edufy\Wire\Client\WireClient;
use Edufy\Wire\Contracts\ContractCatalog;
use Edufy\Wire\Contracts\SchemaValidator;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Illuminate\Support\Facades\DB;
use LogicException;
use Messenger\Tests\Feature\ReverbRealtimeFixture;
use Notifications\Application\Consumers\SweepPendingRealtimeDeliveryIntents;
use Notifications\Application\Ports\Community\RealtimeAlertPort;
use Notifications\Infrastructure\Clients\Community\HttpRealtimeAlertClient;
use Psr\Http\Message\RequestInterface;

final class NotificationsToCommunityReverbChainTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const TABLE = 'ntf_realtime_delivery_intents';

    private const TENANT = 'platform:installation';

    private ReverbRealtimeFixture $reverb;

    private OwnerApplications $owners;

    private string $ownerAddress;

    private string $storage;

    private string $wireSecret;

    private int $wireCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // The owner-boundary runner supplies separate runtime logins and the real integration carrier.
        $root = dirname(base_path(), 2);
        require_once $root.'/tools/testing/OwnerApplications.php';
        require_once $root.'/modules/community/Messenger/tests/Feature/ReverbRealtimeAndChannelAuthTest.php';
        OwnerRuntimeFixture::connect();
        $this->owners = new OwnerApplications;
        $this->storage = TestResourceGuard::storageRoot();
        $this->reverb = new ReverbRealtimeFixture($root.'/apps/community');
        $this->reverb->start();
        $this->wireSecret = bin2hex(random_bytes(24));
        $this->startCommunity();
        self::assertSame(['ready' => true], $this->ownerProbe('reset'));
    }

    protected function tearDown(): void
    {
        if (isset($this->owners)) {
            $this->owners->stop();
        }
        if (isset($this->reverb)) {
            $this->reverb->stop();
        }
        if (isset($this->storage) && is_file($this->storage.'/p82-community-503')) {
            unlink($this->storage.'/p82-community-503');
        }

        OwnerRuntimeFixture::restore();
        parent::tearDown();
    }

    public function test_both_commit_boundaries_recover_and_one_billing_event_fans_out_to_two_recipients(): void
    {
        $first = CallContext::uuid();
        $second = CallContext::uuid();
        $customer = CallContext::uuid();
        $account = CallContext::uuid();
        $billingAccount = 'acct:school:'.CallContext::uuid();
        $seller = 'seller:platform:central';
        config([
            'notifications.billing_alert_recipients' => [
                self::TENANT => [
                    'credit' => [$account => [$first, $second, strtoupper($first)]],
                    'billium' => [$seller => [$billingAccount => [$customer]]],
                ],
                'school:'.CallContext::uuid() => ['credit' => [$account => [CallContext::uuid()]]],
            ],
        ]);
        $balance = $this->event('billing.balance.low', 2, ['account_ref' => $account, 'account_id' => $account]);
        $burn = $this->event('billing.burn.threshold', 2, ['account_ref' => $account, 'account_id' => $account]);
        $invoice = $this->event('billing.invoice.issued', 1, ['sellerRef' => $seller, 'payload' => ['billing_account_ref' => $billingAccount]]);
        $overage = $this->event('billing.overage.billed', 1, ['seller_ref' => $seller, 'billing_account_ref' => $billingAccount]);
        $order = $this->event('commerce.order.paid', 1, ['order_id' => CallContext::uuid(), 'customer_ref' => 'customer:user:'.$customer]);
        $subscription = $this->event('commerce.subscription.changed', 1, ['subscription_ref' => CallContext::uuid(), 'customer_ref' => 'customer:user:'.$customer]);
        $this->relay($balance, $burn, $invoice, $overage, $order, $subscription);
        self::assertSame(1, OwnerRuntimeFixture::replayDeliveries($balance['event_id'], ['notify.route_event']));
        self::assertSame(1, app(Relay::class)->consumeLocal('notify.route_event'));

        self::assertSame(0, $this->wireCalls);
        self::assertSame(8, DB::table(self::TABLE)->where('status', 'pending')->count());
        self::assertSame(2, DB::table(self::TABLE)->where('source_event_id', $balance['event_id'])->count());
        self::assertSame(0, $this->ownerProbe('intents')['pending']);
        $this->owners->stop();
        $this->startCommunity();
        self::assertSame(0, $this->ownerProbe('intents')['pending']);

        // Only the scheduled sweep is invoked after intake. No job dispatch or afterCommit callback is needed.
        $port = $this->port();
        self::assertSame(8, (new SweepPendingRealtimeDeliveryIntents($port))->sweep());
        self::assertSame(8, $this->wireCalls);
        self::assertSame(8, DB::table(self::TABLE)->where('status', 'delivered')->count());
        self::assertSame(8, $this->ownerProbe('intents')['pending']);

        // Community acknowledges while every Reverb intent is still pending. Restart its HTTP process before publishing.
        $this->owners->stop();
        $this->startCommunity();
        self::assertSame(8, $this->ownerProbe('intents')['pending']);
        $port = $this->port();
        [$peerA, $channelA] = $this->subscribe($first);
        [$peerB, $channelB] = $this->subscribe($second);
        [$peerCustomer, $customerChannel] = $this->subscribe($customer);
        self::assertSame(['published' => 8], $this->ownerProbe('sweep'));
        $balanceDeliveries = [];
        foreach ([[$peerA, $channelA], [$peerB, $channelB]] as [$peer, $channel]) {
            $frames = array_column([$peer->expect('edufy.alert', $channel), $peer->expect('edufy.alert', $channel)], null, 'source_event_id');
            self::assertEqualsCanonicalizing([$balance['event_id'], $burn['event_id']], array_keys($frames));
            $balanceDeliveries[] = $frames[$balance['event_id']]['delivery_intent_id'];
        }
        self::assertNotSame(...$balanceDeliveries);
        $customerEvents = [];
        for ($i = 0; $i < 4; $i++) {
            $customerEvents[] = $peerCustomer->expect('edufy.alert', $customerChannel)['source_event_id'];
        }
        self::assertEqualsCanonicalizing(array_column([$order, $subscription, $invoice, $overage], 'event_id'), $customerEvents);

        foreach (DB::table(self::TABLE)->where('source_event_id', $balance['event_id'])->get() as $intent) {
            $port->publish($intent->id, $intent->source_event_id, $intent->recipient_id, $intent->tenant_key,
                json_decode($intent->payload, true, flags: JSON_THROW_ON_ERROR));
        }
        self::assertSame(['published' => 0], $this->ownerProbe('sweep'));
        self::assertSame(2, $this->ownerProbe('intents')['balance']);
    }

    public function test_503_retries_after_backoff_and_s13_refuses_wire_under_sql_locks(): void
    {
        $recipient = CallContext::uuid();
        $account = CallContext::uuid();
        config(['notifications.billing_alert_recipients' => [self::TENANT => ['credit' => [$account => [$recipient]]]]]);
        $event = $this->event('billing.balance.low', 2, ['account_ref' => $account, 'account_id' => $account]);
        $this->relay($event);
        $port = $this->port();
        $intent = DB::table(self::TABLE)->sole();

        try {
            DB::transaction(fn () => $port->publish($intent->id, $event['event_id'], $recipient, self::TENANT,
                ['event_name' => $event['name'], 'entity_ref' => $event['payload']['account_ref']]));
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

    private function relay(array ...$events): void
    {
        self::assertSame(['published' => count($events)], $this->owners->run('commerce',
            'modules/commerce/Marketplace/tests/Fixtures/realtime-alert-carrier.php', $events));
        self::assertSame(count($events), app(Relay::class)->consumeLocal('notify.route_event'));
        foreach ($events as $event) {
            $delivery = array_column(OwnerRuntimeFixture::deliveries($event['event_id']), null, 'consumer_key')['notify.route_event'];
            self::assertSame('completed', $delivery->state);
        }
    }

    private function event(string $name, int $version, array $payload): array
    {
        $contracts = dirname(base_path(), 2).'/contracts';
        $path = "commerce/events/{$name}/v{$version}.schema.json";
        $schema = json_decode(file_get_contents($contracts.'/'.$path), true, flags: JSON_THROW_ON_ERROR);
        $event = $schema['examples'][0];
        $event['event_id'] = CallContext::uuid();
        $event['scope'] = array_replace($event['scope'], ['type' => 'platform', 'id' => null]);
        $event['aggregate_id'] = $event['revision'] = null;
        $event['payload'] = array_replace_recursive($event['payload'], $payload);
        self::assertSame([], (new SchemaValidator($contracts))->validate($event, SchemaValidator::BASE.$path));

        return $event;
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
        $this->ownerAddress = ReverbRealtimeFixture::address();
        $this->owners->serve('community', [[
            'caller' => 'notifications', 'sha256' => hash('sha256', $this->wireSecret),
            'operations' => ['community.realtime.publish_alert'], 'testing' => true,
        ]], [
            'P82_STORAGE' => $this->storage,
            'P82_BROADCAST_CONFIG' => json_encode($this->reverb->broadcastConfig(), JSON_THROW_ON_ERROR),
        ], $this->ownerAddress, 'modules/community/Messenger/tests/Fixtures/realtime-alert-router.php');
    }

    private function ownerProbe(string $path): array
    {
        $reply = (new Client(['timeout' => 5]))->get('http://'.$this->ownerAddress.'/__p82/'.$path);

        return json_decode((string) $reply->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }
}
