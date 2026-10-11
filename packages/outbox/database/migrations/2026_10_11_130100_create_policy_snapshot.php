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
        Schema::create('carrier_policy_snapshot', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('scope_type', 40);
            $table->uuid('scope_id')->nullable();
            $table->unsignedBigInteger('version');
            $table->jsonb('values');
            $table->jsonb('floors');
            $table->timestampTz('fetched_at');
            $table->timestampTz('fresh_until');
        });
        DB::statement('ALTER TABLE carrier_policy_snapshot ADD CONSTRAINT carrier_policy_snapshot_scope_uniq UNIQUE NULLS NOT DISTINCT (scope_type, scope_id)');
        DB::statement("ALTER TABLE carrier_policy_snapshot ADD CONSTRAINT carrier_policy_snapshot_platform_id CHECK ((scope_type = 'platform') = (scope_id IS NULL))");
        Schema::create('carrier_policy_override', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('scope_type', 40);
            $table->uuid('scope_id')->nullable();
            $table->string('setting_key', 80);
            $table->jsonb('value');
            $table->timestampTz('updated_at');
        });
        DB::statement('ALTER TABLE carrier_policy_override ADD CONSTRAINT carrier_policy_override_key_uniq UNIQUE NULLS NOT DISTINCT (scope_type, scope_id, setting_key)');
    }

    public function down(): void
    {
        Schema::dropIfExists('carrier_policy_override');
        Schema::dropIfExists('carrier_policy_snapshot');
    }
};
