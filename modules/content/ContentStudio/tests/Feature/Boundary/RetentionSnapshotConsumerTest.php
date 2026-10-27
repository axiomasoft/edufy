<?php

declare(strict_types=1);

namespace ContentStudio\Tests\Feature\Boundary;

use ContentStudio\Application\Ports\Platform\RetentionDays;
use ContentStudio\Application\Ports\Platform\SettingsPort;
use ContentStudio\Infrastructure\Settings\PolicySnapshotSettings;
use ContentStudio\Infrastructure\Settings\SnapshotRetentionDays;
use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

final class RetentionSnapshotConsumerTest extends ServiceTestCase
{
    use RefreshDatabase;

    private const string KEY = 'privacy.kb_pretraining_retention_days';

    public function test_retention_reads_real_local_settings_and_valid_overrides(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
            self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
            app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 7, self::KEY => 7], []);
            self::assertSame(7, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 30);
            self::assertSame(30, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(7, app(PolicySnapshot::class)->values(app(PolicySnapshot::class)->fresh('platform', null, [self::KEY]))[self::KEY]);
        });
    }

    public function test_missing_tenant_snapshot_never_reuses_another_contour(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 7, self::KEY => 7], []));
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
            $store->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 7, self::KEY => 7], [], strictKeys: ['retention.'.self::KEY.'.days', self::KEY]);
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
}
