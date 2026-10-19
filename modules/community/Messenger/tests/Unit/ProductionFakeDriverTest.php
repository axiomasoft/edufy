<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
use Messenger\Contracts\MessengerMessageRef;
use Messenger\Infrastructure\Chatom\ChatomMessengerDriver;
use Messenger\Infrastructure\Drivers\FakeMessengerDriver;
use Messenger\Infrastructure\Drivers\MessengerDriverManager;

final class ProductionFakeDriverTest extends ServiceTestCase
{
    public function test_production_selection_and_direct_effect_refuse_before_mutation(): void
    {
        $this->app['env'] = 'production';
        config()->set('messenger.driver', 'fake');
        $fake = new FakeMessengerDriver;
        foreach ([$fake, new MessengerDriverManager($fake)] as $driver) {
            foreach ([fn () => $driver->createChannel(ChannelKind::Group, null, ['actor']),
                fn () => $driver->send(new MessengerChannelRef('channel'), 'actor', 'body')] as $effect) {
                try {
                    $effect();
                    self::fail('Production fake performed an effect.');
                } catch (CapabilityUnavailable $error) {
                    self::assertStringContainsString('production_fake_forbidden', $error->getMessage());
                }
            }
        }
        self::assertSame(0, $fake->sendCallCount);
        $this->app['env'] = 'testing';
        self::assertSame([], $fake->history(new MessengerChannelRef('channel'))->messages);
        self::assertNotEmpty($fake->createChannel(ChannelKind::Group, null, ['actor'])->ref);
    }

    public function test_every_realtime_operation_refuses_before_sql_or_http(): void
    {
        Http::preventStrayRequests();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $driver = new ChatomMessengerDriver;
        $channel = new MessengerChannelRef('channel');
        $message = new MessengerMessageRef('message');

        foreach ([
            'create_channel' => fn () => $driver->createChannel(ChannelKind::Group, 'school', ['actor']),
            'direct' => fn () => $driver->direct('actor', 'other', 'school'),
            'add_member' => fn () => $driver->addMember($channel, 'actor'),
            'remove_member' => fn () => $driver->removeMember($channel, 'actor'),
            'send' => fn () => $driver->send($channel, 'actor', 'body', clientMessageId: 'client-message'),
            'delete' => fn () => $driver->delete($channel, $message, 'all'),
            'hide' => fn () => $driver->hide($channel, $message, 'moderator'),
            'history' => fn () => $driver->history($channel),
            'review_history' => fn () => $driver->reviewHistory($channel),
        ] as $method => $operation) {
            try {
                $operation();
                self::fail('Unavailable realtime operation performed an effect: '.$method);
            } catch (CapabilityUnavailable $error) {
                self::assertSame([
                    'error' => [
                        'code' => 'capability_unavailable',
                        'operation' => 'community.chatom.messenger_driver.'.$method,
                        'owner' => 'community',
                        'reason' => 'unavailable:community.realtime.messenger_driver',
                    ],
                ], $error->envelope());
            }
        }

        self::assertSame([], $queries);
        Http::assertNothingSent();
    }

    public function test_erasure_remains_unimplemented_without_sql_or_http(): void
    {
        Http::preventStrayRequests();
        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $result = (new ChatomMessengerDriver)->erase('actor');

        self::assertFalse($result->implemented);
        self::assertFalse($result->success);
        self::assertSame('chatom_adapter_unavailable:community.realtime.messenger_driver', $result->failureReason);
        self::assertSame([], $queries);
        Http::assertNothingSent();
    }
}
