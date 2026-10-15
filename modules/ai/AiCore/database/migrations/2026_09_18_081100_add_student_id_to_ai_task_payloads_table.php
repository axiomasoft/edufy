<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTaskPayload;
use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreignUuid('student_id')->nullable();
            $table->index('student_id', 'ai_task_payloads_student_idx');
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropIndex('ai_task_payloads_student_idx');
            $table->dropColumn('student_id'); // A3.1 removed the cross-service FK; up() adds a plain column
        });
    }

    private function table(): string
    {
        return (new AiTaskPayload)->getTable();
    }
};
