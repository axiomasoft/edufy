<?php

declare(strict_types=1);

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

        // ADR-006: an owner migration changes only its own schema. Publishing this service's setting
        // definitions into the platform settings catalog requires the owning settings protocol, not a migration step.
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        // Canonical settings remain in config/settings.php; rollback does not delete definitions.
    }
};
