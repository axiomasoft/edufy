<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Platform\Database\Seeders\SetScopeLevelsSeeder;
use Platform\Domain\Models\SetScopeLevel;
use Platform\Infrastructure\Settings\SettingsCatalog;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        if (Schema::hasTable('set_scope_levels') && SetScopeLevel::query()->count() === 0) {
            (new SetScopeLevelsSeeder)->run();
        }

        app(SettingsCatalog::class)->synchronize();
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        // Canonical settings remain in config/settings.php; rollback does not delete definitions.
    }
};
