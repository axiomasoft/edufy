<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

/**
 * Gov showcase settings are defined in config/settings.php (gov.aggregate_suppression_k*).
 * Migration marker for P13.3 catalog sync — no extra DDL.
 */
return new class extends Migration
{
    public function up(): void {}

    public function down(): void {}
};
