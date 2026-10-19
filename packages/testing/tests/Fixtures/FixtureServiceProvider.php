<?php

declare(strict_types=1);

namespace Edufy\Testing\Tests\Fixtures;

use Illuminate\Support\ServiceProvider;

final class FixtureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('edufy.testing.fixture', 'registered');
    }
}
