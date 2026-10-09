<?php

declare(strict_types=1);

use ContentStudio\Application\Ports\Platform\SettingsCatalogSync;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        // Scope levels are seeded by their owner (platform); content only asks for a catalog sync.
        app(SettingsCatalogSync::class)->synchronize();
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        // Canonical settings remain in config/settings.php; rollback does not delete definitions.
    }
};
