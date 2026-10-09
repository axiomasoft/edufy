<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::create('set_scope_levels', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 30)->unique('set_scope_levels_key_uniq');
            $table->smallInteger('precedence')->unique('set_scope_levels_precedence_uniq');
            $table->string('carrier_table', 63)->nullable();
            $table->string('owner_module', 20);
            $table->jsonb('resolvers');
            $table->text('description');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE set_scope_levels ADD CONSTRAINT set_scope_levels_platform_carrier_sync CHECK ((key = 'platform') = (carrier_table IS NULL))");
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('set_scope_levels');
    }
};
