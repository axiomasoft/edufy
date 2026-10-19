<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;
use Government\Tests\Feature\Reporting\Fixtures\DailyConsoleFixtureProvider;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

// PHP auto_prepend_file: the target remains the unmodified production apps/government/artisan.
require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
require __DIR__.'/DailyConsoleFixtureProvider.php';
TestResourceGuard::configure(getenv('EDUFY_TEST_APP'));
RegisterProviders::merge([DailyConsoleFixtureProvider::class]);
