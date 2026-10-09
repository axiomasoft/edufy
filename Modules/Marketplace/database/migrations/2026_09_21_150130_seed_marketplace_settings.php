<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Platform\Contracts\SettingsPort;
use Edufy\Kernel\Tenancy\TenantContext;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Infrastructure\Settings\SettingsCatalog;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        if (Schema::hasTable('set_scope_levels') && SetScopeLevel::query()->count() === 0) {
            (new SetScopeLevelsSeeder)->run();
        }

        app(SettingsCatalog::class)->synchronize();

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
