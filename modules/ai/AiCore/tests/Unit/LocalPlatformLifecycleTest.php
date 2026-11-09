<?php

declare(strict_types=1);

namespace AiCore\Tests\Unit;

use AiCore\Application\Ports\Platform\DataLifecycleRegistry;
use AiCore\Application\Ports\Platform\RetentionDays;
use AiCore\Application\Ports\Platform\SettingsPort;
use AiCore\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use AiCore\Infrastructure\Settings\SnapshotRetentionDays;
use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\ErasureHandler;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Kernel\Lifecycle\RetentionPolicy;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;

final class LocalPlatformLifecycleTest extends ServiceTestCase
{
    private function registries(): array
    {
        return [
            DataLifecycleRegistry::class => LocalDataLifecycleRegistry::class,
        ];
    }

    public function test_boot_wires_local_policy_and_erasure_reads(): void
    {
        $snapshot = app(LocalLifecycleRegistry::class)->snapshot();
        $models = array_keys($snapshot['policies']);
        foreach ($snapshot['erasures'] as $declaration) {
            if ($declaration['retention_basis'] !== null) {
                $models = [...$models, ...$declaration['models']];
            }
        }
        $models = array_values(array_unique($models));
        sort($models);
        self::assertNotEmpty($models);
        self::assertNotEmpty($snapshot['erasures']);
        foreach ($this->registries() as $port => $class) {
            $registry = app($port);
            self::assertInstanceOf($class, $registry);
            $resolved = array_keys($registry->policies());
            sort($resolved);
            self::assertSame($models, $resolved);
            foreach ($models as $model) {
                $policy = $registry->policyFor($model);
                self::assertInstanceOf(RetentionPolicy::class, $policy);
                self::assertSame($model, $policy->model());
            }
            self::assertSame(array_keys($snapshot['erasures']), array_keys($registry->erasureHandlers()));
            foreach ($snapshot['erasures'] as $declaration) {
                foreach ($declaration['models'] as $model) {
                    self::assertInstanceOf($declaration['handler'], $registry->erasureFor($model));
                }
            }
        }
        self::assertSame($snapshot, app(LocalLifecycleRegistry::class)->snapshot());
    }

    public function test_retain_basis_keeps_registration_order_and_never_purges(): void
    {
        $snapshot = app(LocalLifecycleRegistry::class)->snapshot();
        $model = array_key_first($snapshot['policies']);
        self::assertNotNull($model);
        $policy = $snapshot['policies'][$model];
        $handler = reset($snapshot['erasures'])['handler'];
        foreach ($this->registries() as $class) {
            $declarations = new LocalLifecycleRegistry(static fn (): bool => true);
            $registry = new $class(app(), $declarations);
            $registry->registerErasure('retained', $handler, [$model], 'existing retention basis');
            $registry->register($model, $policy);
            self::assertSame('retain', $registry->policyFor($model)->mechanism());
            self::assertSame(['existing retention basis'], $registry->policyFor($model)->guards());
            self::assertSame('', $registry->policyFor($model)->settingKey());
            self::assertSame(0, $registry->policyFor($model)->purge(CarbonImmutable::now())->purged);
            self::assertSame([$model], array_keys($registry->policies()));
            self::assertInstanceOf(ErasureHandler::class, $registry->erasureFor($model));

            $declarations = new LocalLifecycleRegistry(static fn (): bool => true);
            $registry = new $class(app(), $declarations);
            $registry->register($model, $policy);
            $registry->registerErasure('retained', $handler, [$model], 'existing retention basis');
            self::assertInstanceOf($policy, $registry->policyFor($model));
        }
    }

    public function test_local_registry_keeps_foreign_class_and_pending_context_guards(): void
    {
        $local = app(LocalLifecycleRegistry::class);
        $before = $local->snapshot();
        foreach ($this->registries() as $port => $class) {
            $registry = app($port);
            try {
                $registry->register('ForeignService\\PersonalData', stdClass::class);
                self::fail('Foreign lifecycle declarations were accepted.');
            } catch (LogicException $error) {
                self::assertStringContainsString('Foreign lifecycle class', $error->getMessage());
            }
            foreach (['policyFor', 'erasureFor'] as $method) {
                try {
                    $registry->$method(stdClass::class);
                    self::fail('An undeclared lifecycle class was resolved.');
                } catch (LogicException $error) {
                    self::assertStringContainsString('Missing', $error->getMessage());
                }
            }
            $visited = 0;
            try {
                $registry->forEachContext(function () use (&$visited): void {
                    $visited++;
                });
                self::fail('Pending tenant discovery executed a callback.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString('data_lifecycle_registry.forEachContext', $error->getMessage());
            }
            self::assertSame(0, $visited);
        }
        self::assertSame($before, $local->snapshot());
    }

    #[DataProvider('retentionValues')]
    public function test_retention_uses_the_day_alias_and_preserves_positive_integer_units(mixed $value, bool $valid): void
    {
        self::assertInstanceOf(SnapshotRetentionDays::class, app(RetentionDays::class));
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->with('retention.privacy.existing_retention_days.days')->andReturn($value);
        $retention = new SnapshotRetentionDays($settings);
        if (! $valid) {
            $this->expectException(LogicException::class);
        }
        self::assertSame($value, $retention->days('privacy.existing_retention_days'));
    }

    public static function retentionValues(): array
    {
        return ['positive' => [31, true], 'small day value' => [5, true], 'zero' => [0, false], 'negative' => [-1, false], 'string' => ['31', false], 'float' => [31.0, false], 'boolean' => [true, false], 'missing' => [null, false]];
    }

    public function test_years_hours_floors_and_existing_aliases_keep_their_exact_keys_and_values(): void
    {
        foreach (['privacy.crisis_event_retention_years' => 5, 'platform.outbox_delivered_retention_hours' => 24,
            'privacy.att_retention_floor_days' => 730, 'retention.privacy.ai_task_retention_days.days' => 90] as $key => $value) {
            $settings = \Mockery::mock(SettingsPort::class);
            $settings->shouldReceive('resolve')->once()->with($key)->andReturn($value);
            self::assertSame($value, (new SnapshotRetentionDays($settings))->days($key));
        }
    }

    public function test_retention_propagates_unavailability_and_keeps_provider_io_pending(): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->andThrow(new CapabilityUnavailable('settings', 'platform', 'snapshot_unavailable'));
        $retention = new SnapshotRetentionDays($settings);
        try {
            $retention->days('privacy.existing_retention_days');
            self::fail('Unavailable settings produced a retention default.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('snapshot_unavailable', $error->getMessage());
        }
        $called = false;
        try {
            $retention->during('privacy.existing_retention_days', function () use (&$called): void {
                $called = true;
            });
            self::fail('The owner policy lock was bypassed.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('retention_days.during', $error->getMessage());
        }
        self::assertFalse($called);
    }
}
