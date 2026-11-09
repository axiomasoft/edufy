<?php

declare(strict_types=1);

namespace Government\Tests\Fixtures;

use Government\Domain\Reporting\AnnualReportSource;
use Illuminate\Support\ServiceProvider;

/** Explicit synthetic source status for the real Files→Government callback process. */
final class SyntheticAnnualSourceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (getenv('APP_ENV') !== 'testing') {
            throw new \LogicException('Synthetic annual source fixture requires testing.');
        }
        // ServiceWorker verifies the complete run-owned storage/database guard after provider boot.
        require_once __DIR__.'/SyntheticAnnualSource.php';
        $this->app->instance(AnnualReportSource::class, new SyntheticAnnualSource);
    }
}

return [...require dirname(__DIR__, 5).'/apps/government/bootstrap/providers.php', SyntheticAnnualSourceProvider::class];
