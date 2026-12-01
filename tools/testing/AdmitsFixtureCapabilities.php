<?php

declare(strict_types=1);

namespace Edufy\Tools\Testing;

use Edufy\Runtime\ServiceCatalog;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use LogicException;

/** Run the real capability checks against a catalog private to this test application. */
trait AdmitsFixtureCapabilities
{
    private function admitFixtureCapabilities(string ...$capabilities): void
    {
        $catalog = ServiceCatalog::read('capabilities.json');
        foreach ($capabilities as $id) {
            if (! isset($catalog['capabilities'][$id])) {
                throw new LogicException("Unknown fixture capability {$id}");
            }
            $catalog['capabilities'][$id]['available'] = true;
        }

        $original = $this->app->bootstrapPath();
        $fixture = storage_path('fixture-bootstrap-'.Str::uuid7());
        File::copyDirectory($original.'/catalog', $fixture.'/catalog');
        File::put($fixture.'/catalog/capabilities.json', json_encode($catalog, JSON_THROW_ON_ERROR));
        $this->app->useBootstrapPath($fixture);
        $this->beforeApplicationDestroyed(function () use ($original, $fixture): void {
            $this->app->useBootstrapPath($original);
            File::deleteDirectory($fixture);
        });
    }
}
