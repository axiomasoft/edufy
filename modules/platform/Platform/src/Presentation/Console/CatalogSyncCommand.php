<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Lifecycle\LifecycleCatalog;
use Platform\Infrastructure\Settings\SettingsCatalog;

/**
 * PLAN2.P4.6: release-job entry point for the Platform catalogs. Idempotent: an unchanged catalog is a no-op,
 * definitions absent from the catalogs are marked inactive (SettingsCatalog::synchronize).
 */
final class CatalogSyncCommand extends Command
{
    protected $signature = 'platform:catalog:sync';

    protected $description = 'Проверить lifecycle и синхронизировать настройки из contracts/<service>/platform/v1';

    public function handle(SettingsCatalog|false|null $settings = null, LifecycleCatalog|false|null $lifecycle = null): int
    {
        OwnerAdmission::require('platform.console.catalogsynccommand');
        // Check the complete immutable lifecycle release before any settings projection is written.
        $catalogs = OwnerAdmission::resolve($lifecycle, LifecycleCatalog::class)->declarations();
        OwnerAdmission::resolve($settings, SettingsCatalog::class)->synchronize();
        $this->info('lifecycle catalogs validated: '.count($catalogs).' services');
        $this->info('settings catalog synchronized');

        return self::SUCCESS;
    }
}
