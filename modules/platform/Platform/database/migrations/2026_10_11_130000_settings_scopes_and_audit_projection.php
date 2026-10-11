<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        DB::statement('ALTER TABLE set_scope_levels DROP CONSTRAINT set_scope_levels_platform_carrier_sync');
        DB::statement("ALTER TABLE set_scope_levels ADD CONSTRAINT set_scope_levels_platform_carrier_sync CHECK ((key IN ('platform', 'ministry', 'club')) = (carrier_table IS NULL))");
        foreach ([
            ['club', 42, 'Непрозрачный контур кружка'],
            ['ministry', 75, 'Непрозрачный контур министерства'],
        ] as [$key, $precedence, $description]) {
            DB::statement(
                "INSERT INTO set_scope_levels (id, key, precedence, carrier_table, owner_module, resolvers, description, is_active, created_at, updated_at)
                 SELECT gen_random_uuid(), ?, ?, NULL, 'platform', '[\"set\"]'::jsonb, ?, true, now(), now()
                 WHERE NOT EXISTS (SELECT 1 FROM set_scope_levels WHERE key = ?)",
                [$key, $precedence, $description, $key],
            );
        }
        Schema::create('set_scope_ancestry', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('child_level', 30);
            $table->uuid('child_id');
            $table->string('parent_level', 30);
            $table->uuid('parent_id');
            $table->timestampsTz();
            $table->unique(['child_level', 'child_id', 'parent_level'], 'set_scope_ancestry_edge_uniq');
            $table->foreign('child_level')->references('key')->on('set_scope_levels')->restrictOnDelete();
            $table->foreign('parent_level')->references('key')->on('set_scope_levels')->restrictOnDelete();
        });
        Schema::create('audit_projection', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->string('producer', 40);
            $table->unsignedBigInteger('revision');
            $table->string('action', 120);
            $table->string('scope_type', 40)->nullable();
            $table->string('scope_id', 80)->nullable();
            $table->jsonb('payload');
            $table->timestampTz('occurred_at');
            $table->timestampTz('projected_at');
        });
        Schema::create('audit_projection_cursor', function (Blueprint $table): void {
            $table->string('consumer_key', 80)->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->uuid('cursor')->nullable();
        });
        DB::table('audit_projection_cursor')->insert([
            'consumer_key' => 'platform.audit.project',
            'revision' => 0,
            'cursor' => null,
        ]);
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('audit_projection_cursor');
        Schema::dropIfExists('audit_projection');
        Schema::dropIfExists('set_scope_ancestry');
        DB::table('set_scope_levels')->whereIn('key', ['ministry', 'club'])->delete();
        DB::statement('ALTER TABLE set_scope_levels DROP CONSTRAINT set_scope_levels_platform_carrier_sync');
        DB::statement("ALTER TABLE set_scope_levels ADD CONSTRAINT set_scope_levels_platform_carrier_sync CHECK ((key = 'platform') = (carrier_table IS NULL))");
    }
};
