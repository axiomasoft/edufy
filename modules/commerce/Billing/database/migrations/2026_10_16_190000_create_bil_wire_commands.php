<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        Schema::create('bil_wire_commands', function (Blueprint $table): void {
            $table->string('caller_service', 63);
            $table->uuid('operation_id');
            $table->char('input_hash', 64);
            $table->string('authorization_binding', 160);
            $table->unsignedSmallInteger('http_status');
            $table->jsonb('response_body');
            $table->timestampTz('retain_until');
            $table->timestampTz('created_at');
            $table->primary(['caller_service', 'operation_id']);
        });
        DB::statement("ALTER TABLE bil_wire_commands ADD CONSTRAINT bil_wire_commands_body CHECK (jsonb_typeof(response_body) = 'object')");
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');
        if (Schema::hasTable('bil_wire_commands')) {
            DB::statement('ALTER TABLE bil_wire_commands ADD CONSTRAINT command_custody_requires_empty CHECK (false)');
        }
        Schema::dropIfExists('bil_wire_commands');
    }
};
