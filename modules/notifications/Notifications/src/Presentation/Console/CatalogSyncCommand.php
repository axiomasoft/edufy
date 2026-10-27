<?php

declare(strict_types=1);

namespace Notifications\Presentation\Console;

use Illuminate\Console\Command;
use Notifications\Application\Categories\SynchronizeCategoryCatalog;

/** Explicit owner release command; registration does not run a sync during application boot. */
final class CatalogSyncCommand extends Command
{
    protected $signature = 'notifications:catalog:sync';

    protected $description = 'Synchronize Notifications categories from producer release catalogs';

    public function handle(SynchronizeCategoryCatalog $catalog): int
    {
        $this->info('Notifications category catalog synchronized: '.$catalog->synchronize().' changes');

        return self::SUCCESS;
    }
}
