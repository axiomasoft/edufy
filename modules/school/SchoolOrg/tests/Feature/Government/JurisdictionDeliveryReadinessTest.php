<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Government;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;

/** The prepared consumer stays inactive until U2 review and authenticated delivery evidence exist. */
final class JurisdictionDeliveryReadinessTest extends ServiceTestCase
{
    public function test_jurisdiction_consumer_is_resolvable_but_not_subscribed(): void
    {
        self::assertInstanceOf(JurisdictionChangedConsumer::class, app(JurisdictionChangedConsumer::class));
        $registry = app(EventRegistry::class);
        self::assertNotContains(JurisdictionChangedConsumer::NAME, array_column($registry->all(), 'name'));
        $this->expectException(CapabilityUnavailable::class);
        $registry->subscriber(JurisdictionChangedConsumer::CONSUMER_KEY);
    }
}
