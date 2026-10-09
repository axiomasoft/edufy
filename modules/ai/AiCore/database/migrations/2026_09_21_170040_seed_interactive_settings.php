<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Settings\SettingsCatalog;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        app(SettingsCatalog::class)->synchronize();
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        // Definitions remain in config/settings.php.
    }
};
