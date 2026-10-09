<?php

declare(strict_types=1);

use Marketplace\Application\Ports\Platform\SettingsCatalogSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        app(SettingsCatalogSync::class)->synchronize();
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        // Definitions remain in config/settings.php.
    }
};
