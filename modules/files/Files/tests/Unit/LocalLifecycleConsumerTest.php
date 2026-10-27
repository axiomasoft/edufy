<?php

declare(strict_types=1);

namespace Files\Tests\Unit;

use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Files\Application\Ports\Platform\DataLifecycleRegistry;
use Files\Domain\Models\File;
use Files\Infrastructure\Lifecycle\FileRetentionPolicy;
use Files\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;

final class LocalLifecycleConsumerTest extends ServiceTestCase
{
    public function test_local_registry_keeps_the_existing_purge_and_erasure_guards(): void
    {
        $registry = app(DataLifecycleRegistry::class);
        self::assertInstanceOf(LocalDataLifecycleRegistry::class, $registry);
        $local = app(LocalLifecycleRegistry::class);
        $before = $local->snapshot();
        self::assertSame(FileRetentionPolicy::class, $local->policyClass(File::class));
        foreach (['policyFor' => 'files.retention.settings', 'erasureFor' => 'files.erasure.coordinator'] as $method => $capability) {
            try {
                $registry->$method(File::class);
                self::fail('An unavailable Files operation was resolved.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString($capability, $error->getMessage());
            }
        }
        self::assertSame($before, $local->snapshot());
    }

    public function test_context_discovery_stays_pending_before_any_operation(): void
    {
        $called = false;
        try {
            app(DataLifecycleRegistry::class)->forEachContext(function () use (&$called): void {
                $called = true;
            });
            self::fail('Pending discovery executed a Files operation.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('data_lifecycle_registry.forEachContext', $error->getMessage());
        }
        self::assertFalse($called);
    }
}
