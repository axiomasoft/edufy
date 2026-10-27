<?php

declare(strict_types=1);

namespace AiCore\Tests\Feature\Boundary;

use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Infrastructure\Settings\PolicySnapshotSettings;
use AiCore\Infrastructure\Settings\SnapshotRetentionDays;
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

    private const string KEY = 'privacy.ai_task_retention_days';

    public function test_retention_reads_real_local_settings_and_valid_overrides(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
            self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
            app(PolicySnapshot::class)->remember('platform', null, 1, [self::KEY => 90], []);
            self::assertSame(90, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 120);
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(90, app(PolicySnapshot::class)->values(app(PolicySnapshot::class)->fresh('platform', null, [self::KEY]))[self::KEY]);
        });
    }

    public function test_missing_tenant_snapshot_never_reuses_another_contour(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, [self::KEY => 90], []));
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
            $store->remember('platform', null, 1, [self::KEY => 90], [], strictKeys: [self::KEY]);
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

    public function test_alias_snapshot_coverage_preserves_canonical_overrides_and_strict_invalidation(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $alias = 'retention.'.self::KEY.'.days';
            $store = app(PolicySnapshot::class);
            $store->remember('platform', null, 1, [$alias => 90, self::KEY => 90], [], keys: [$alias], strictKeys: [$alias, self::KEY]);
            self::assertSame(90, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 120);
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(1, $store->markStale([self::KEY], 2));
            try {
                app(RetentionDays::class)->days(self::KEY);
                self::fail('An alias snapshot bypassed canonical strict invalidation.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('snapshot_stale_in_transaction', $error->getMessage());
            }
            self::assertSame(1, DB::table('carrier_policy_override')->where('setting_key', self::KEY)->count());
            self::assertSame(0, DB::table('carrier_policy_override')->where('setting_key', $alias)->count());
        });
    }

    public function test_fresh_snapshot_does_not_authorize_retention_callbacks_or_context_traversal(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), function () use ($tenant): void {
            app(PolicySnapshot::class)->remember('platform', null, 1, [self::KEY => 90], []);
            self::assertSame(90, app(RetentionDays::class)->days(self::KEY));
            $before = DB::table('carrier_policy_snapshot')->first();
            $visited = 0;
            $operation = function () use (&$visited): void {
                $visited++;
            };
            foreach ([
                fn () => app(RetentionDays::class)->during(self::KEY, $operation),
                fn () => app(DataLifecycleRegistry::class)->forEachContext($operation),
            ] as $attempt) {
                try {
                    $attempt();
                    self::fail('A local snapshot authorized a lifecycle callback.');
                } catch (CapabilityUnavailable) {
                    self::assertSame(0, $visited);
                }
                $tenant->assertKey(TenantKey::platform());
            }
            self::assertEquals($before, DB::table('carrier_policy_snapshot')->first());
            self::assertSame(0, DB::table('carrier_policy_override')->count());
        });
    }
}
