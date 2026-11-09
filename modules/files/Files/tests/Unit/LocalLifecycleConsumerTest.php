<?php

declare(strict_types=1);

namespace Files\Tests\Unit;

use Carbon\CarbonImmutable;
use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Runtime\Capabilities;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Files\Application\Ports\Platform\DataLifecycleRegistry;
use Files\Domain\Models\File;
use Files\Infrastructure\Erasure\FileErasureHandler;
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

    public function test_direct_policy_and_erasure_calls_cannot_bypass_the_pending_capabilities(): void
    {
        $manifest = app(Capabilities::class);
        $operations = [
            'files.retention.settings' => fn () => (new FileRetentionPolicy($manifest))->purge(CarbonImmutable::now('UTC')),
            'files.erasure.coordinator' => fn () => (new FileErasureHandler($manifest))->erase('01920000-0000-7000-8000-0000000000c1'),
        ];

        foreach ($operations as $capability => $operation) {
            try {
                $operation();
                self::fail('A direct Files lifecycle call bypassed its pending capability.');
            } catch (CapabilityUnavailable $error) {
                self::assertStringContainsString($capability, $error->getMessage());
            }
        }
    }
}
