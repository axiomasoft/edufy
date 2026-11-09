<?php

declare(strict_types=1);

namespace SchoolOrg\Tests\Feature\Government;

use Edufy\Kernel\Events\EventRegistry;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Console\Scheduling\Schedule;
use SchoolOrg\Infrastructure\Messaging\JurisdictionChangedConsumer;

/** Composition check; authenticated delivery is exercised by GovernmentSchoolDeliveryTest. */
final class JurisdictionDeliveryReadinessTest extends ServiceTestCase
{
    public function test_jurisdiction_consumer_is_subscribed_without_loading_government(): void
    {
        self::assertInstanceOf(JurisdictionChangedConsumer::class, app(JurisdictionChangedConsumer::class));
        $registry = app(EventRegistry::class);
        self::assertContains(JurisdictionChangedConsumer::NAME, array_column($registry->all(), 'name'));
        self::assertIsCallable($registry->subscriber(JurisdictionChangedConsumer::CONSUMER_KEY));
        self::assertFalse(class_exists('Government\\Domain\\Ministry\\Events\\SchoolJurisdictionChanged'));
    }

    public function test_school_schedules_the_existing_outbox_transport_each_minute(): void
    {
        $sweeps = array_values(array_filter(app(Schedule::class)->events(),
            static fn ($event): bool => str_contains($event->command ?? '', 'edufy:outbox:sweep')));
        self::assertCount(1, $sweeps);
        self::assertSame('* * * * *', $sweeps[0]->expression);
        self::assertTrue($sweeps[0]->withoutOverlapping);
    }
}
