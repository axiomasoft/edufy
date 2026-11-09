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
use LogicException;

final class RetentionSnapshotConsumerTest extends ServiceTestCase
{
    use RefreshDatabase;

    private const string KEY = 'privacy.ai_task_retention_days';

    public function test_retention_reads_real_local_settings_and_valid_overrides(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            self::assertInstanceOf(PolicySnapshotSettings::class, app(SettingsPort::class));
            self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
            app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 90, self::KEY => 90], []);
            self::assertSame(90, app(RetentionDays::class)->days(self::KEY));
            app(SettingsPort::class)->put(self::KEY, 'platform', null, 120);
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(90, app(PolicySnapshot::class)->values(app(PolicySnapshot::class)->fresh('platform', null, [self::KEY]))[self::KEY]);
        });
    }

    public function test_missing_tenant_snapshot_never_reuses_another_contour(): void
    {
        $tenant = app(TenantContext::class);
        $tenant->runFor(TenantKey::platform(), fn () => app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 90, self::KEY => 90], []));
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
            $store->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 90, self::KEY => 90], [], strictKeys: ['retention.'.self::KEY.'.days', self::KEY]);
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
            app(PolicySnapshot::class)->remember('platform', null, 1, ['retention.'.self::KEY.'.days' => 90, self::KEY => 90], []);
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

    public function test_alias_reads_share_canonical_overrides_at_contour_and_finer_levels(): void
    {
        $school = new TenantKey('school', '01920000-0000-7000-8000-0000000000a1');
        app(TenantContext::class)->runFor($school, function () use ($school): void {
            $alias = 'retention.'.self::KEY.'.days';
            app(PolicySnapshot::class)->remember('school', $school->id, 1, [$alias => 90, self::KEY => 90], []);
            $settings = app(SettingsPort::class);
            $settings->put(key: self::KEY, level: 'school', scopeId: $school->id, value: 120);
            self::assertSame([$alias => 120, self::KEY => 120], $settings->resolveMany([$alias, self::KEY]));
            $settings->put(key: self::KEY, level: 'class_subject', scopeId: '01920000-0000-7000-8000-0000000000c1', value: 150);
            self::assertSame(150, $settings->resolve(key: $alias, scopeIds: ['class_subject' => '01920000-0000-7000-8000-0000000000c1']));
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            $settings->forget(key: self::KEY, level: 'class_subject', scopeId: '01920000-0000-7000-8000-0000000000c1');
            self::assertSame(120, $settings->resolve(key: $alias, scopeIds: ['class_subject' => '01920000-0000-7000-8000-0000000000c1']));
            foreach ([
                fn () => $settings->put(key: $alias, level: 'school', scopeId: $school->id, value: 160),
                fn () => $settings->forget(key: $alias, level: 'school', scopeId: $school->id),
            ] as $write) {
                try {
                    $write();
                    self::fail('An alias opened a second override namespace.');
                } catch (LogicException $error) {
                    self::assertStringContainsString('read-only', $error->getMessage());
                }
            }
            $settings->forget(key: self::KEY, level: 'school', scopeId: $school->id);
            self::assertSame(90, app(RetentionDays::class)->days(self::KEY));
            self::assertSame(0, DB::table('carrier_policy_override')->count());
        });
    }

    public function test_canonical_only_cache_cannot_substitute_for_an_uncovered_alias_in_a_transaction(): void
    {
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            app(PolicySnapshot::class)->remember('platform', null, 1, [self::KEY => 90], []);
            $this->expectException(CapabilityUnavailable::class);
            $this->expectExceptionMessage('snapshot_stale_in_transaction');
            app(RetentionDays::class)->days(self::KEY);
        });
    }

    public function test_strict_alias_expires_exactly_at_fresh_until_even_with_a_local_override(): void
    {
        $this->travelTo(now()->startOfSecond());
        app(TenantContext::class)->runFor(TenantKey::platform(), function (): void {
            $alias = 'retention.'.self::KEY.'.days';
            $store = app(PolicySnapshot::class);
            $store->remember('platform', null, 1, [$alias => 90, self::KEY => 90], [], freshSeconds: 10, strictKeys: [$alias, self::KEY]);
            app(SettingsPort::class)->put(key: self::KEY, level: 'platform', scopeId: null, value: 120);
            $expiry = now()->addSeconds(10);
            $this->travelTo($expiry->copy()->subMicrosecond());
            self::assertSame(120, app(RetentionDays::class)->days(self::KEY));
            $this->travelTo($expiry);
            $this->expectException(CapabilityUnavailable::class);
            $this->expectExceptionMessage('snapshot_stale_in_transaction');
            app(RetentionDays::class)->days(self::KEY);
        });
    }
}
