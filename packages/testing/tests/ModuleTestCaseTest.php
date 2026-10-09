<?php

declare(strict_types=1);

namespace Edufy\Testing\Tests;

use Edufy\Testing\ModuleTestCase;
use Edufy\Testing\Tests\Fixtures\FixtureServiceProvider;

final class ModuleTestCaseTest extends ModuleTestCase
{
    protected function moduleProviders(): array
    {
        return [FixtureServiceProvider::class];
    }

    public function test_only_declared_module_providers_are_registered(): void
    {
        self::assertSame('registered', $this->app->make('edufy.testing.fixture'));
        self::assertNotNull($this->app->getProvider(FixtureServiceProvider::class));
        self::assertSame('testing', $this->app->environment());
    }
}
