<?php

declare(strict_types=1);

namespace Platform\Presentation\Console;

use Illuminate\Console\Command;
use Platform\Infrastructure\Composition\OwnerAdmission;
use Platform\Infrastructure\Settings\SettingsCatalog;

/**
 * PLAN2.P4.6: release-job entry point for the Platform catalogs. Idempotent: an unchanged catalog is a no-op,
 * definitions absent from the catalogs are marked inactive (SettingsCatalog::synchronize).
 */
final class CatalogSyncCommand extends Command
{
    protected $signature = 'platform:catalog:sync';

    protected $description = 'Синхронизировать каталоги Platform (настройки) из contracts/<service>/platform/v1';

    public function handle(SettingsCatalog|false|null $settings = null): int
    {
        OwnerAdmission::require('platform.console.catalogsynccommand');
        OwnerAdmission::resolve($settings, SettingsCatalog::class)->synchronize();
        $this->info('settings catalog synchronized');

        return self::SUCCESS;
    }
}
