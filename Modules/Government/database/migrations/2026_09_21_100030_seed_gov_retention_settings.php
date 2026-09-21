<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * Gov retention keys are defined in config/settings.php (gov.ministry_staff_retention_days).
 * Migration marker for P13.5 catalog sync — no extra DDL.
 */
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
