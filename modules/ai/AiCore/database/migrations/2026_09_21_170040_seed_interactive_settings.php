<?php

declare(strict_types=1);

use AiCore\Application\Ports\Platform\SettingsCatalogSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        app(SettingsCatalogSync::class)->synchronize();
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        // Definitions remain in config/settings.php.
    }
};
