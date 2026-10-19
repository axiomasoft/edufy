<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Moderation\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        Schema::create('mod_manual_crisis_signals', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->uuid('report_id');
            $table->string('trigger_source', 40);
            $table->timestampTz('created_at');
            $table->unique(['school_id', 'report_id']);
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('moderation.migrations.execute');
        if (Schema::hasTable('mod_manual_crisis_signals')) {
            DB::statement('ALTER TABLE mod_manual_crisis_signals ADD CONSTRAINT manual_signal_custody_requires_empty CHECK (false)');
        }
        Schema::dropIfExists('mod_manual_crisis_signals');
    }
};
