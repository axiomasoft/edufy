<?php

declare(strict_types=1);

namespace App\Runtime;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\ProviderRepository;

final class SealedProviderRepository extends ProviderRepository
{
    public function __construct(RuntimeApplication $application, private readonly CacheIdentity $cache)
    {
        parent::__construct($application, new Filesystem, $cache->path('services'));
    }

    public function loadManifest()
    {
        $this->manifestPath = $this->cache->path('services');
        $manifest = parent::loadManifest();
        if ($manifest !== null) {
            $this->validateManifest($manifest);
        }

        return $manifest;
    }

    public function writeManifest($manifest)
    {
        $manifest = array_merge(['when' => []], $manifest);
        $this->validateManifest($manifest);
        $this->cache->write('services', '<?php return '.var_export($manifest, true).';');

        return $manifest;
    }

    private function validateManifest(array $manifest): void
    {
        if ($manifest != $this->app->composition->servicesManifest()) {
            throw new \RuntimeException('Service provider eager/deferred/event registrations differ from composition.');
        }
    }
}
