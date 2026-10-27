<?php

declare(strict_types=1);

namespace Notifications\Tests\Unit;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Events\EventBus;
use Edufy\Kernel\Events\EventRegistry;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Outbox\LocalEventBus;
use Edufy\Outbox\LocalEventRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use LogicException;
use Notifications\Application\Ports\Platform\PartitionRetentionPort;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Domain\Models\Notification;
use Notifications\Infrastructure\Lifecycle\NotificationPartitionMaintenance;
use Notifications\Infrastructure\Lifecycle\NotificationRetentionPolicy;
use Notifications\Infrastructure\Settings\PolicySnapshotSettings;
use Notifications\Infrastructure\Settings\SnapshotRetentionDays;
use Notifications\Infrastructure\Unavailable\PlatformPartitionRetentionPort;
use PHPUnit\Framework\Attributes\DataProvider;

final class NotificationRetentionCompositionTest extends ServiceTestCase
{
    public function test_local_policy_declaration_and_metadata_resolve_without_enabling_purge(): void
    {
        self::assertSame(NotificationRetentionPolicy::class, app(LocalLifecycleRegistry::class)->policyClass(Notification::class));

        $policy = app(NotificationRetentionPolicy::class);
        self::assertSame(Notification::class, $policy->model());
        self::assertSame('detach-drop', $policy->mechanism());
        self::assertSame('ntf.retention_days', $policy->settingKey());
        self::assertSame(['effective_retention', 'crisis_retention_floor'], $policy->guards());
    }

    public function test_retention_composition_remains_disabled_while_publisher_stays_local(): void
    {
        foreach ([
            SettingsPort::class => 'notifications.settings.resolve',
            RetentionDays::class => 'notifications.lifecycle.retention',
            PartitionRetentionPort::class => 'notifications.lifecycle.purge',
        ] as $port => $capability) {
            try {
                app($port);
                self::fail('Pending Notifications composition was enabled: '.$port);
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString($capability, $error->getMessage());
            }
        }

        self::assertInstanceOf(LocalEventRegistry::class, app(EventRegistry::class));
        self::assertInstanceOf(LocalEventBus::class, app(EventBus::class));
    }

    public function test_disabled_policy_refuses_before_resolving_partition_maintenance(): void
    {
        $resolved = false;
        app()->bind(NotificationPartitionMaintenance::class, function () use (&$resolved): never {
            $resolved = true;
            throw new LogicException('Disabled purge reached partition maintenance.');
        });

        try {
            app(NotificationRetentionPolicy::class)->purge(CarbonImmutable::parse('2026-10-27T00:00:00Z'));
            self::fail('Disabled policy attempted a purge.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('notifications.lifecycle.purge', $error->getMessage());
        }
        self::assertFalse($resolved);
    }

    #[DataProvider('settingUnits')]
    public function test_retention_reads_use_only_day_aliases_without_converting_units(string $key, string $snapshotKey, int $value): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->with($snapshotKey)->andReturn($value);

        self::assertSame($value, (new SnapshotRetentionDays($settings))->days($key));
    }

    public static function settingUnits(): iterable
    {
        yield 'canonical notification days' => ['ntf.retention_days', 'retention.ntf.retention_days.days', 90];
        yield 'existing alias is not aliased again' => ['retention.ntf.retention_days.days', 'retention.ntf.retention_days.days', 90];
        yield 'hours retain their unit and canonical key' => ['platform.outbox_delivered_retention_hours', 'platform.outbox_delivered_retention_hours', 72];
        yield 'years retain their unit and canonical key' => ['example.retention_years', 'example.retention_years', 7];
        yield 'policy floors retain their canonical key' => ['crisis.retention_floor', 'crisis.retention_floor', 365];
    }

    #[DataProvider('invalidDays')]
    public function test_invalid_snapshot_days_never_fall_back_to_a_default(mixed $value): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->with('retention.ntf.retention_days.days')->andReturn($value);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Retention requires a finite positive number: ntf.retention_days');
        (new SnapshotRetentionDays($settings))->days('ntf.retention_days');
    }

    public static function invalidDays(): iterable
    {
        foreach ([null, 0, -1, 90.0, '90', false, []] as $value) {
            yield [$value];
        }
    }

    public function test_unavailable_snapshot_is_not_replaced_by_default_days(): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $unavailable = new CapabilityUnavailable('settings', 'platform', 'snapshot_unavailable');
        $settings->shouldReceive('resolve')->once()->with('retention.ntf.retention_days.days')->andThrow($unavailable);

        $this->expectExceptionObject($unavailable);
        (new SnapshotRetentionDays($settings))->days('ntf.retention_days');
    }

    public function test_snapshot_cannot_substitute_for_owner_policy_locks(): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldNotReceive('resolve');
        $called = false;

        try {
            (new SnapshotRetentionDays($settings))->during('ntf.retention_days', function (int $days) use (&$called): void {
                $called = true;
            });
            self::fail('A snapshot allowed an operation without the owner policy locks.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('notifications.platform.retention_days.during', $error->getMessage());
        }
        self::assertFalse($called);
    }

    public function test_partition_adapter_refuses_before_invoking_a_purge_guard(): void
    {
        $called = false;
        try {
            (new PlatformPartitionRetentionPort)->purge('notifications', CarbonImmutable::parse('2026-10-27T00:00:00Z'), function () use (&$called): ?string {
                $called = true;

                return null;
            });
            self::fail('Pending partition adapter attempted a purge.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('notifications.platform.partition_retention_port.purge', $error->getMessage());
        }
        self::assertFalse($called);
    }

    public function test_partition_adapter_cannot_discover_foreign_partition_groups(): void
    {
        $partitions = new PlatformPartitionRetentionPort;
        foreach (['groups', 'accountGroups'] as $method) {
            try {
                iterator_to_array($partitions->$method('notifications_2020_01'));
                self::fail('Pending partition adapter discovered partition groups.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('notifications.platform.partition_retention_port.'.$method, $error->getMessage());
            }
        }
    }

    public function test_snapshot_alias_cannot_create_an_independent_override_namespace(): void
    {
        $settings = new PolicySnapshotSettings;
        $alias = 'retention.ntf.retention_days.days';
        foreach ([
            fn () => $settings->put($alias, 'platform', null, 1),
            fn () => $settings->forget($alias, 'platform', null),
        ] as $write) {
            try {
                $write();
                self::fail('A retention alias opened an independent override namespace.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Retention snapshot aliases are read-only', $error->getMessage());
            }
        }
    }
}
