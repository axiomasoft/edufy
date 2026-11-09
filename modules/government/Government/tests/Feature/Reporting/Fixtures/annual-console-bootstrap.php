<?php

declare(strict_types=1);

use Edufy\Testing\TestResourceGuard;
use Government\Tests\Feature\Reporting\Fixtures\AnnualConsoleFixtureProvider;
use Illuminate\Foundation\Bootstrap\RegisterProviders;

require getenv('EDUFY_TEST_APP').'/vendor/autoload.php';
require __DIR__.'/AnnualConsoleFixtureProvider.php';
TestResourceGuard::configure(getenv('EDUFY_TEST_APP'));
RegisterProviders::merge([AnnualConsoleFixtureProvider::class]);
