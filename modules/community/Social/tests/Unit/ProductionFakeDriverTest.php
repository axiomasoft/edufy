<?php

declare(strict_types=1);

namespace Social\Tests\Unit;

use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Social\Contracts\PrivacyDescriptor;
use Social\Contracts\SocialScope;
use Social\Contracts\SocialSurface;
use Social\Infrastructure\Drivers\FakeSocialDriver;
use Social\Infrastructure\Drivers\SocialDriverManager;

final class ProductionFakeDriverTest extends ServiceTestCase
{
    public function test_production_selection_and_direct_effect_refuse_before_mutation(): void
    {
        $this->app['env'] = 'production';
        config()->set('social.driver', 'fake');
        $fake = new FakeSocialDriver;
        $privacy = new PrivacyDescriptor(SocialScope::Public, [], SocialScope::Public, SocialScope::Public,
            SocialScope::Public, SocialScope::Public, []);
        foreach ([$fake, new SocialDriverManager($fake)] as $driver) {
            try {
                $driver->publish('actor', SocialSurface::cases()[0], $privacy);
                self::fail('Production fake published.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('production_fake_forbidden', $error->getMessage());
            }
        }
        self::assertSame([], $fake->posts);
        self::assertSame(0, $fake->publishCallCount);
        $this->app['env'] = 'testing';
        self::assertNotEmpty($fake->publish('actor', SocialSurface::cases()[0], $privacy)->ref);
        self::assertSame(1, $fake->publishCallCount);
    }
}
