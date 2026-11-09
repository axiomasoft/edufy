<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table('ai_sessions', fn (Blueprint $table) => $table->uuid('closure_claim_id')->nullable());
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE ai_sessions ADD CONSTRAINT ai_sessions_claim_rollback_safe CHECK (closure_claim_id IS NULL)');
            DB::statement('ALTER TABLE ai_sessions DROP CONSTRAINT ai_sessions_claim_rollback_safe');
            Schema::table('ai_sessions', fn (Blueprint $table) => $table->dropColumn('closure_claim_id'));
        });
    }
};
