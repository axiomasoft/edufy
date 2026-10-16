<?php

declare(strict_types=1);

use Government\Domain\Models\GovProjectionGeneration;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table((new GovProjectionGeneration)->getTable(), function (Blueprint $table): void {
            $table->uuid('lease_token')->nullable();
            $table->timestampTz('lease_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        $table = (new GovProjectionGeneration)->getTable();
        // PostgreSQL migrations are transactional. Keep admission closed through the check and DDL.
        DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        if (DB::table($table)->whereNotNull('lease_token')->exists()) {
            throw new LogicException('Cannot remove used daily generation lease fences. Retain generation custody.');
        }
        Schema::table($table, function (Blueprint $table): void {
            $table->dropColumn(['lease_token', 'lease_expires_at']);
        });
    }
};
