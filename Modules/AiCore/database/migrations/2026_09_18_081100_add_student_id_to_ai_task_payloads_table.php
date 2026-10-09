<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTaskPayload;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreignUuid('student_id')->nullable()->constrained(table: 'users')->nullOnDelete();
            $table->index('student_id', 'ai_task_payloads_student_idx');
        });
    }

    public function down(): void
    {
        \AiCore\Infrastructure\Composition\OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropIndex('ai_task_payloads_student_idx');
            $table->dropConstrainedForeignId('student_id');
        });
    }

    private function table(): string
    {
        return (new AiTaskPayload)->getTable();
    }
};
