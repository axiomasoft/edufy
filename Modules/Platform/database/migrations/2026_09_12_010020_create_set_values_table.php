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
        Schema::create('set_values', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('definition_key', 80);
            $table->string('scope_level', 30);
            $table->string('scope_type', 63)->nullable();
            $table->uuid('scope_id')->nullable();
            $table->jsonb('value');
            // 2026.08.06-EDUFY-BUILD P2.2 замыкает FK updated_by → users (ON DELETE SET NULL).
            $table->uuid('updated_by')->nullable()->index();
            $table->timestampsTz();
            $table->foreign('definition_key')->references('key')->on('set_definitions')->restrictOnDelete();
            $table->foreign('scope_level', 'set_values_scope_level_fk')->references('key')->on('set_scope_levels')->restrictOnDelete();
            $table->index(['scope_type', 'scope_id']);
        });
        DB::statement("ALTER TABLE set_values ADD CONSTRAINT set_values_platform_scope_sync CHECK ((scope_level = 'platform') = (scope_type IS NULL AND scope_id IS NULL))");
        DB::statement('ALTER TABLE set_values ADD CONSTRAINT set_values_scope_pair_sync CHECK ((scope_type IS NULL) = (scope_id IS NULL))');
        DB::statement('ALTER TABLE set_values ADD CONSTRAINT set_values_scope_uniq UNIQUE NULLS NOT DISTINCT (definition_key, scope_type, scope_id)');
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('set_values');
    }
};
