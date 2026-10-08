<?php

declare(strict_types=1);

namespace App\Runtime;

final class CompileEventCache extends \Illuminate\Foundation\Console\EventCacheCommand
{
    protected $signature = 'runtime:compile-events';

    public function handle()
    {
        if (! $this->laravel->selection->isBuild()) {
            throw new \RuntimeException('Cache compilation requires the explicit build runner.');
        }
        $this->laravel->cacheIdentity->write('events', '<?php return '.var_export($this->getEvents(), true).';');

        return 0;
    }
}
