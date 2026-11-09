<?php

declare(strict_types=1);

namespace Notifications\Tests\Unit;

use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Notifications\Application\Ports\Platform\DataLifecycleRegistry;
use Notifications\Application\Ports\Platform\RetentionDays;
use Notifications\Application\Ports\Platform\SettingsPort;
use Notifications\Domain\Models\NotificationPreference;
use Notifications\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;
use Notifications\Infrastructure\Settings\SnapshotRetentionDays;

final class LocalLifecycleConsumerTest extends ServiceTestCase
{
    public function test_composition_keeps_the_existing_context_and_retention_guards(): void
    {
        foreach ([DataLifecycleRegistry::class => 'notifications.lifecycle.contexts', RetentionDays::class => 'notifications.lifecycle.retention'] as $port => $capability) {
            try {
                app($port);
                self::fail('Pending Notifications composition was enabled.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString($capability, $error->getMessage());
            }
        }
    }

    public function test_local_retention_basis_resolves_without_foreign_models_or_traversal(): void
    {
        $declarations = app(LocalLifecycleRegistry::class);
        $before = $declarations->snapshot();
        $registry = new LocalDataLifecycleRegistry(app(), $declarations);
        $policy = $registry->policyFor(NotificationPreference::class);
        $contour = $declarations->erasureContour(NotificationPreference::class);
        self::assertSame(NotificationPreference::class, $policy->model());
        self::assertSame('retain', $policy->mechanism());
        self::assertSame([$before['erasures'][$contour]['retention_basis']], $policy->guards());
        $called = false;
        try {
            $registry->forEachContext(function () use (&$called): void {
                $called = true;
            });
            self::fail('Pending discovery executed a notification operation.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('data_lifecycle_registry.forEachContext', $error->getMessage());
        }
        self::assertFalse($called);
        self::assertSame($before, $declarations->snapshot());
    }

    public function test_retention_adapter_delegates_the_day_alias_to_settings(): void
    {
        $settings = \Mockery::mock(SettingsPort::class);
        $settings->shouldReceive('resolve')->once()->with('retention.ntf.retention_days.days')->andReturn(90);
        self::assertSame(90, (new SnapshotRetentionDays($settings))->days('ntf.retention_days'));
    }
}
