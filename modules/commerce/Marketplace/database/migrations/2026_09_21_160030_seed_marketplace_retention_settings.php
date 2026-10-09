<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Marketplace\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::getConnection()->pretending()) {
            return;
        }

        // A3.1 (ADR-006): an owner migration changes only its own schema. Publishing this service's setting
        // definitions into the platform settings catalog is the settings protocol (pending:B4.1), not a migration step.
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        // Definitions remain in config/settings.php.
    }
};
