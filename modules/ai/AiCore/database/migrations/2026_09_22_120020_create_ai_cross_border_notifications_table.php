<?php

declare(strict_types=1);

use AiCore\Domain\Compliance\Models\AiCrossBorderNotification;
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
        $table = (new AiCrossBorderNotification)->getTable();

        Schema::create($table, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('recipient_id')
                ->constrained(table: (new AiCrossBorderRecipient)->getTable())
                ->restrictOnDelete();
            $table->text('purpose');
            $table->string('legal_basis', 100);
            $table->jsonb('subject_categories');
            $table->jsonb('data_categories');
            $table->date('submitted_at');
            $table->date('review_deadline');
            $table->string('verdict', 20);
            $table->date('verdict_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('recorded_by')->constrained(table: (new User)->getTable())->restrictOnDelete();
            $table->timestamps();
        });

        DB::statement(
            "ALTER TABLE {$table} ADD CONSTRAINT ai_cross_border_notifications_verdict_check CHECK (verdict IN ('pending', 'allowed', 'restricted', 'prohibited'))",
        );
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::dropIfExists((new AiCrossBorderNotification)->getTable());
    }
};
