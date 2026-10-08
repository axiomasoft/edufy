<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\PackageManifest;

final class ClosedPackageManifest extends PackageManifest
{
    public function __construct(private readonly CompositionManifest $composition, private readonly CacheIdentity $cache)
    {
        parent::__construct(new Filesystem, $composition->selection->receipt['base_path'], $cache->path('packages'));
    }

    public function build()
    {
        $this->cache->write('packages', '<?php return '.var_export($this->approved(), true).';');
        $this->manifest = null;
    }

    protected function getManifest()
    {
        $path = $this->cache->path('packages');
        if (! is_file($path)) {
            $this->build();
        }
        $actual = require $this->cache->path('packages');
        if ($actual !== $this->approved()) {
            throw new \RuntimeException('Cached package manifest differs from the closed composition.');
        }

        return $actual;
    }

    private function approved(): array
    {
        // Providers already have an exact ordered position in process.providers.
        return ['edufy/composition' => ['providers' => [], 'aliases' => $this->composition->process()['aliases']]];
    }
}
