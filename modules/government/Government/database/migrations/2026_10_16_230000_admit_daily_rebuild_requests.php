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
            $table->string('request_key', 200)->nullable()->unique();
        });
    }

    public function down(): void
    {
        $table = (new GovProjectionGeneration)->getTable();
        DB::statement("LOCK TABLE {$table} IN ACCESS EXCLUSIVE MODE");
        if (DB::table($table)->whereNotNull('request_key')->orWhere('status', 'pending')->exists()) {
            throw new LogicException('Cannot remove pending or used daily requests. Retain generation custody.');
        }
        Schema::table($table, function (Blueprint $table): void {
            $table->dropUnique(['request_key']);
            $table->dropColumn('request_key');
        });
    }
};
