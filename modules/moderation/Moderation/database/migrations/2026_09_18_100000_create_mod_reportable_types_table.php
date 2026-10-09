<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Moderation\Domain\Models\ReportableType;

return new class extends Migration
{
    public function up(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 60)->unique();
            $table->string('owner_module', 20);
            $table->string('carrier', 12);
            $table->string('target_table', 63)->nullable();
            $table->string('prescreen_policy', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('description');
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reportable_types_carrier_chk CHECK (carrier IN ('local_id', 'external_ref'))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT mod_reportable_types_table_sync CHECK ((carrier = 'local_id') = (target_table IS NOT NULL))");

        $now = now('UTC');
        DB::table($this->table())->insert([
            [
                'id' => (string) Str::uuid7(),
                'type' => 'users',
                'owner_module' => 'identity',
                'carrier' => 'local_id',
                'target_table' => 'users',
                'prescreen_policy' => null,
                'is_active' => true,
                'description' => 'User profile report target',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'type' => 'mkt_listings',
                'owner_module' => 'marketplace',
                'carrier' => 'local_id',
                'target_table' => 'mkt_listings',
                'prescreen_policy' => null,
                'is_active' => true,
                'description' => 'Marketplace listing report target',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'type' => 'chatom_message',
                'owner_module' => 'messenger',
                'carrier' => 'external_ref',
                'target_table' => null,
                'prescreen_policy' => null,
                'is_active' => true,
                'description' => 'Chatom message external ref report target',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'type' => 'sockit_post',
                'owner_module' => 'social',
                'carrier' => 'external_ref',
                'target_table' => null,
                'prescreen_policy' => null,
                'is_active' => true,
                'description' => 'SocKit post external ref report target',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => (string) Str::uuid7(),
                'type' => 'sockit_comment',
                'owner_module' => 'social',
                'carrier' => 'external_ref',
                'target_table' => null,
                'prescreen_policy' => null,
                'is_active' => true,
                'description' => 'SocKit comment external ref report target',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        \Moderation\Infrastructure\Composition\OwnerAdmission::require('moderation.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ReportableType)->getTable();
    }
};
