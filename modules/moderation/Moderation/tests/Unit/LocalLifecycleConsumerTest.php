<?php

declare(strict_types=1);

namespace Moderation\Tests\Unit;

use Edufy\Kernel\Lifecycle\LocalLifecycleRegistry;
use Edufy\Runtime\CapabilityUnavailable;
use Edufy\Testing\ServiceTestCase;
use Moderation\Application\Ports\Platform\DataLifecycleRegistry;
use Moderation\Infrastructure\Lifecycle\LocalDataLifecycleRegistry;

final class LocalLifecycleConsumerTest extends ServiceTestCase
{
    public function test_boot_reads_owner_local_policies_and_preserves_every_retention_basis(): void
    {
        $registry = app(DataLifecycleRegistry::class);
        self::assertInstanceOf(LocalDataLifecycleRegistry::class, $registry);
        $snapshot = app(LocalLifecycleRegistry::class)->snapshot();
        self::assertNotEmpty($snapshot['erasures']);
        $models = array_keys($snapshot['policies']);
        foreach ($snapshot['erasures'] as $declaration) {
            foreach ($declaration['models'] as $model) {
                self::assertInstanceOf($declaration['handler'], $registry->erasureFor($model));
                if ($declaration['retention_basis'] !== null) {
                    $models[] = $model;
                    if (! $declaration['policies_present_at_registration'][$model]) {
                        self::assertSame('retain', $registry->policyFor($model)->mechanism());
                        self::assertSame([$declaration['retention_basis']], $registry->policyFor($model)->guards());
                    }
                }
            }
        }
        $models = array_values(array_unique($models));
        sort($models);
        $policies = $registry->policies();
        $resolved = array_keys($policies);
        sort($resolved);
        self::assertSame($models, $resolved);
        foreach ($policies as $model => $policy) {
            self::assertSame($model, $policy->model());
            $policyClass = $snapshot['policies'][$model] ?? null;
            if ($policyClass !== null) {
                self::assertInstanceOf($policyClass, $policy);
            }
        }
        self::assertSame(array_keys($snapshot['erasures']), array_keys($registry->erasureHandlers()));
        self::assertSame($snapshot, app(LocalLifecycleRegistry::class)->snapshot());
    }

    public function test_pending_context_discovery_never_executes_the_callback(): void
    {
        $called = false;
        try {
            app(DataLifecycleRegistry::class)->forEachContext(function () use (&$called): void {
                $called = true;
            });
            self::fail('Pending discovery executed a lifecycle operation.');
        } catch (CapabilityUnavailable $error) {
            self::assertStringContainsString('data_lifecycle_registry.forEachContext', $error->getMessage());
        }
        self::assertFalse($called);
    }
}
