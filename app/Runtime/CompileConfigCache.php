<?php

declare(strict_types=1);

namespace App\Runtime;

final class CompileConfigCache extends \Illuminate\Foundation\Console\ConfigCacheCommand
{
    protected $signature = 'runtime:compile-config';

    public function handle()
    {
        if (! $this->laravel->selection->isBuild()) {
            throw new \RuntimeException('Cache compilation requires the explicit build runner.');
        }
        $config = $this->getFreshConfiguration();
        $cache = $this->laravel->cacheIdentity;
        $cache->write('config', '<?php return '.var_export($config, true).';');
        $roundtrip = require $cache->path('config');
        if ($roundtrip !== $config) {
            throw new \RuntimeException('Configuration cache roundtrip failed.');
        }

        return 0;
    }
}
