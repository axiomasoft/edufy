<?php

declare(strict_types=1);

namespace Marketplace\Tests\Feature\Boundary;

use Edufy\Kernel\Tenancy\TenantContext;
use Edufy\Kernel\Tenancy\TenantKey;
use Edufy\Outbox\PolicySnapshot;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\CommittedDatabase;
use Edufy\Testing\OwnerRuntimeFixture;
use Edufy\Testing\ServiceTestCase;
use Edufy\Tools\Testing\OwnerApplications;
use Illuminate\Support\Facades\DB;
use LogicException;
use Marketplace\Application\Ports\Platform\RetentionDays;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Marketplace\Infrastructure\Settings\PolicySnapshotSettings;
use Marketplace\Infrastructure\Settings\SnapshotRetentionDays;

require_once dirname(__DIR__, 6).'/tools/testing/OwnerApplications.php';

final class RetentionSnapshotConsumerTest extends ServiceTestCase
{
    use CommittedDatabase;

    private const string KEY = 'privacy.mkt_live_recording_retention_days';

    public function test_retention_reads_real_local_settings_and_valid_overrides(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(function (): void {
            self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
            self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
            app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 365, self::KEY => 365, 'privacy.mkt_live_recording_floor_days' => 90], [self::KEY => 90]);
            self::assertSame(365, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 400);
            self::assertSame(400, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(365, app(PolicySnapshot::class)->values(app(PolicySnapshot::class)->fresh('platform', null, [self::KEY]))[self::KEY]);
        }));
    }

    public function test_missing_tenant_snapshot_never_reuses_another_contour(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 365, self::KEY => 365], []));
        $school = new TenantKey('school', '01920000-0000-7000-8000-0000000000a1');
        $tenant->runFor($school, fn () => DB::transaction(function () use ($tenant, $school): void {
            try {
                app(RetentionDays::class)->days(self::KEY);
                self::fail('A missing school snapshot used a platform default.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('snapshot_stale_in_transaction', $error->getMessage());
            }
            $tenant->assertKey($school);
        }));
        self::assertSame(1, DB::table('carrier_policy_snapshot')->count());
        self::assertSame(0, DB::table('carrier_policy_override')->count());
    }

    public function test_strict_invalidation_reaches_the_retention_consumer_without_effects(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(function (): void {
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
        }));
    }

    public function test_canonical_and_finer_overrides_cannot_weaken_a_new_retention_floor(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(function (): void {
            $alias = 'retention.'.self::KEY.'.days';
            $floor = 'privacy.mkt_live_recording_floor_days';
            $store = app(PolicySnapshot::class);
            $settings = app(SettingsPort::class);
            $store->remember('platform', null, 1, [$alias => 365, self::KEY => 365, $floor => 90], [self::KEY => 90]);
            $settings->put(key: self::KEY, level: 'platform', scopeId: null, value: 120);
            $settings->put(key: self::KEY, level: 'class_subject', scopeId: '01920000-0000-7000-8000-0000000000c1', value: 100);
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(100, $settings->resolve(key: $alias, scopeIds: ['class_subject' => '01920000-0000-7000-8000-0000000000c1']));
            $store->remember('platform', null, 2, [$alias => 365, self::KEY => 365, $floor => 180], [self::KEY => 180]);
            self::assertSame(180, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(180, $settings->resolve(key: self::KEY));
            self::assertSame(180, $settings->resolve(key: $alias, scopeIds: ['class_subject' => '01920000-0000-7000-8000-0000000000c1']));
            foreach (['platform' => null, 'class_subject' => '01920000-0000-7000-8000-0000000000c1'] as $level => $scopeId) {
                try {
                    $settings->put(key: self::KEY, level: $level, scopeId: $scopeId, value: 179);
                    self::fail('A canonical override weakened the new minimum.');
                } catch (LogicException $error) {
                    self::assertStringContainsString('минимума', $error->getMessage());
                }
            }
            self::assertSame(0, DB::table('carrier_policy_override')->where('setting_key', $alias)->count());
        }));
    }

    public function test_strict_minimum_invalidation_blocks_alias_reads_and_canonical_override_writes(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), fn () => DB::transaction(function (): void {
            $alias = 'retention.'.self::KEY.'.days';
            $floor = 'privacy.mkt_live_recording_floor_days';
            $store = app(PolicySnapshot::class);
            $store->remember('platform', null, 1, [$alias => 365, self::KEY => 365, $floor => 90], [self::KEY => 90], strictKeys: [$alias, self::KEY, $floor]);
            app(SettingsPort::class)->put(key: self::KEY, level: 'platform', scopeId: null, value: 120);
            self::assertSame(1, $store->markStale([$floor], 2));
            try {
                app(RetentionDays::class)->days(self::KEY);
                self::fail('A strict minimum invalidation was bypassed.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('snapshot_stale_in_transaction', $error->getMessage());
            }
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('устарел');
            app(SettingsPort::class)->put(key: self::KEY, level: 'platform', scopeId: null, value: 400);
        }));
    }

    public function test_day_alias_pull_preserves_the_real_owner_minimum_and_canonical_local_writes(): void
    {
        $owners = new OwnerApplications;
        OwnerRuntimeFixture::connect();
        OwnerRuntimeFixture::resetTransport('platform');
        try {
            $owners->run('platform', 'modules/platform/Platform/tests/Fixtures/policy-snapshot.php', ['action' => 'seed']);
            $secret = bin2hex(random_bytes(24));
            $url = $owners->serve('platform', [['caller' => 'commerce', 'sha256' => hash('sha256', $secret),
                'operations' => ['platform.settings.snapshot_v2'], 'testing' => true]]);
            config(['wire.platform' => ['url' => $url, 'secret' => $secret]]);
            app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
                $key = 'privacy.mkt_live_recording_retention_days';
                $alias = 'retention.'.$key.'.days';
                $floorKey = 'privacy.mkt_live_recording_floor_days';
                $store = app(PolicySnapshot::class);
                self::assertSame(0, DB::transactionLevel());
                $days = app(RetentionDays::class)->days($key);
                $row = $store->fresh('platform', null, [$alias, $key, $floorKey]);
                self::assertNotNull($row);
                $values = $store->values($row);
                self::assertSame($values[$alias], $days);
                self::assertSame($values[$key], $days);
                $minimum = $values[$floorKey];
                self::assertIsInt($minimum);
                self::assertSame([$key => $minimum], json_decode($row->floors, true));
                $settings = app(SettingsPort::class);
                try {
                    $settings->put(key: $key, level: 'platform', scopeId: null, value: $minimum - 1);
                    self::fail('The pulled territorial minimum was lost.');
                } catch (LogicException $error) {
                    self::assertStringContainsString('минимума', $error->getMessage());
                }
                $settings->put(key: $key, level: 'platform', scopeId: null, value: $minimum + 1);
                self::assertSame($minimum + 1, app(RetentionDays::class)->days($key));
                self::assertSame(1, DB::table('carrier_policy_override')->where('setting_key', $key)->count());
                self::assertSame(0, DB::table('carrier_policy_override')->where('setting_key', $alias)->count());
                self::assertSame(1, $store->markStale([$floorKey], (int) $row->version + 1));
                self::assertNull($store->fresh('platform', null, [$alias]));
            });
        } finally {
            $owners->stop();
            app(TenantContext::class)->clear();
            OwnerRuntimeFixture::restore();
        }
    }
}
