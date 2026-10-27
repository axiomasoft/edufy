<?php

declare(strict_types=1);

namespace Government\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Government\Application\Ports\Platform\RetentionDays;
use Government\Application\Ports\Platform\SettingsPort;
use Government\Infrastructure\Settings\PolicySnapshotSettings;
use Government\Infrastructure\Settings\SnapshotRetentionDays;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

final class RetentionSnapshotConsumerTest extends ServiceTestCase
{
    use RefreshDatabase;

    private const string KEY = 'gov.ministry_staff_retention_days';

    public function test_retention_reads_real_local_settings_and_valid_overrides(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
            self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
            app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 365, self::KEY => 365], []);
            self::assertSame(365, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 400);
            self::assertSame(400, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(365, app(PolicySnapshot::class)->values(app(PolicySnapshot::class)->fresh('platform', null, [self::KEY]))[self::KEY]);
        });
    }

    public function test_missing_tenant_snapshot_never_reuses_another_contour(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 365, self::KEY => 365], []));
        $school = new TenantKey('school', '01920000-0000-7000-8000-0000000000a1');
        $tenant->runFor($school, function () use ($tenant, $school): void {
            try {
                app(RetentionDays::class)->days(self::KEY);
                self::fail('A missing school snapshot used a platform default.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('snapshot_stale_in_transaction', $error->getMessage());
            }
            $tenant->assertKey($school);
        });
        self::assertSame(1, DB::table('carrier_policy_snapshot')->count());
        self::assertSame(0, DB::table('carrier_policy_override')->count());
    }

    public function test_strict_invalidation_reaches_the_retention_consumer_without_effects(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $store = app(PolicySnapshot::class);
            $store->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 365, self::KEY => 365], [], strictKeys: ['retention.'.self::KEY.'.days', self::KEY]);
            self::assertSame(1, $store->markStale([self::KEY], 2));
            $before = DB::table('carrier_policy_snapshot')->first();
            try {
                app(RetentionDays::class)->days(self::KEY);
                self::fail('A strict stale snapshot supplied retention.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('snapshot_stale_in_transaction', $error->getMessage());
            }
            self::assertEquals($before, DB::table('carrier_policy_snapshot')->first());
            self::assertSame(0, DB::table('carrier_policy_override')->count());
        });
    }

    public function test_zero_retention_alias_keeps_the_existing_positive_integer_guard(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $alias = 'retention.'.self::KEY.'.days';
            $store = app(PolicySnapshot::class);
            $store->remember('platform', null, 1, [$alias => 0, self::KEY => 0], []);
            self::assertSame(0, $store->values($store->fresh('platform', null, [$alias]))[$alias]);
            $this->expectException(\LogicException::class);
            $this->expectExceptionMessage('finite positive number');
            app(RetentionDays::class)->days(self::KEY);
        });
    }
}
