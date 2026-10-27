<?php

declare(strict_types=1);

namespace Platform\Tests\Support;

use Edufy\Wire\Contracts\ContractCatalog;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Platform\Infrastructure\Lifecycle\LifecycleCatalog;
use Platform\Infrastructure\Settings\SettingsCatalog;

/** Test-owned release files exercise the production loader, including changes between syncs. */
function catalogDefinitions(?array $entries = null): array
{
    if ($entries === null) {
        return app(SettingsCatalog::class)->definitions();
    }
    if (! app()->bound('platform.tests.catalog_directory')) {
        $directory = storage_path('framework/testing/catalog-'.Str::uuid7());
        mkdir($directory.'/_shared', 0700, true);
        mkdir($directory.'/platform/platform/v1', 0700, true);
        foreach (glob(app(ContractCatalog::class)->contractsDir.'/*/platform/v1/lifecycle.json') ?: [] as $file) {
            $target = $directory.'/'.basename(dirname($file, 3)).'/platform/v1';
            if (! is_dir($target)) {
                mkdir($target, 0700, true);
            }
            copy($file, $target.'/lifecycle.json');
        }
        app()->instance('platform.tests.catalog_directory', $directory);
        app()->instance(SettingsCatalog::class, new SettingsCatalog(new ContractCatalog($directory)));
        app()->instance(LifecycleCatalog::class,
            new LifecycleCatalog(new ContractCatalog($directory)));
    }
    $directory = app('platform.tests.catalog_directory');
    file_put_contents($directory.'/platform/platform/v1/settings.json', json_encode(
        ['service' => 'platform', 'definitions' => $entries], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION,
    ));

    return $entries;
}

function clearCatalogFiles(): void
{
    if (app()->bound('platform.tests.catalog_directory')) {
        (new Filesystem)->deleteDirectory(app('platform.tests.catalog_directory'));
    }
}
