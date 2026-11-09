<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiRunIntent;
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
        Schema::table($this->table(), fn (Blueprint $table) => $table->jsonb('lease_maintenance')->nullable());
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        DB::transaction(function (): void {
            // Even a terminal row retains the used command identity and recovery budget.
            DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT ai_lease_rollback_safe CHECK (lease_maintenance IS NULL)");
            DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT ai_lease_rollback_safe");
            Schema::table($this->table(), fn (Blueprint $table) => $table->dropColumn('lease_maintenance'));
        });
    }

    private function table(): string
    {
        return (new AiRunIntent)->getTable();
    }
};
