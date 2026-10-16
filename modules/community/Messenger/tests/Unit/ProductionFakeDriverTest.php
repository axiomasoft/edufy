<?php

declare(strict_types=1);

namespace Messenger\Tests\Unit;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Messenger\Contracts\ChannelKind;
use Messenger\Contracts\MessengerChannelRef;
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
}
