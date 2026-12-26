<?php

declare(strict_types=1);

namespace Edufy\Testing;

use Edufy\Sdk\ModuleManifest;
use PHPUnit\Framework\TestCase;

/**
 * Abstract compliance suite verifying baseline architectural invariants for any module manifest.
 */
abstract class ModuleComplianceSuite extends TestCase
{
    abstract protected function manifest(): ModuleManifest;

    public function test_manifest_declares_valid_identity(): void
    {
        $manifest = $this->manifest();
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9-]*$/', $manifest->moduleSlug());
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9]*$/', $manifest->serviceId());
        self::assertMatchesRegularExpression('/^[a-z0-9-]+\/[a-z0-9-]+$/', $manifest->composerPackage());
    }

    public function test_manifest_operations_are_loadable_classes(): void
    {
        foreach ($this->manifest()->operationClasses() as $class) {
            self::assertTrue(class_exists($class), "Declared operation class does not exist: {$class}");
        }
    }

    public function test_manifest_service_provider_is_loadable_when_declared(): void
    {
        $provider = $this->manifest()->serviceProviderClass();
        if ($provider !== null) {
            self::assertTrue(class_exists($provider), "Declared ServiceProvider does not exist: {$provider}");

            return;
        }
        $this->addToAssertionCount(1);
    }
}
