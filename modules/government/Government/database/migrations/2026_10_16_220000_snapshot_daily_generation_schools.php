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
            $table->jsonb('school_ids_snapshot')->nullable();
        });
    }

    public function down(): void
    {
        $table = (new GovProjectionGeneration)->getTable();
        DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        if (DB::table($table)->whereNotNull('school_ids_snapshot')->exists()) {
            throw new LogicException('Cannot remove used daily school snapshots. Retain generation custody.');
        }
        Schema::table($table, function (Blueprint $table): void {
            $table->dropColumn('school_ids_snapshot');
        });
    }
};
