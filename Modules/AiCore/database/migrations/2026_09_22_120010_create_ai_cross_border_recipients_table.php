<?php

declare(strict_types=1);

use AiCore\Domain\Compliance\Models\AiCrossBorderRecipient;
use Identity\Domain\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        $table = (new AiCrossBorderRecipient)->getTable();

        Schema::create($table, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider_adapter', 100);
            $table->string('recipient_name');
            $table->text('recipient_address');
            $table->jsonb('recipient_contacts');
            $table->jsonb('processing_countries');
            $table->string('adequacy_status', 20);
            $table->date('assessment_date');
            $table->text('protection_measures');
            $table->text('termination_conditions');
            $table->string('dpa_reference', 200)->nullable();
            $table->date('dpa_signed_at')->nullable();
            $table->boolean('prohibits_model_training');
            $table->foreignUuid('recorded_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT ai_cross_border_recipients_adequacy_check CHECK (adequacy_status IN ('adequate', 'non_adequate', 'unknown'))",
        );
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists((new AiCrossBorderRecipient)->getTable());
    }
};
