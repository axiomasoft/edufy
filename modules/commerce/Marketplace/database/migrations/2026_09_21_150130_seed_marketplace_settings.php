<?php

declare(strict_types=1);

use Marketplace\Application\Ports\Platform\SettingsCatalogSync;
use Marketplace\Application\Ports\Platform\SettingsPort;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Edufy\Kernel\Tenancy\TenantContext;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        app(SettingsCatalogSync::class)->synchronize();

        app(TenantContext::class)->runPlatform(function (): void {
            app(SettingsPort::class)->put(
                key: 'marketplace.adult_age_years',
                level: 'platform',
                scopeId: null,
                value: 18,
            );
        });
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        // Canonical settings remain in config/settings.php; rollback does not delete definitions.
    }
};
