<?php

declare(strict_types=1);

use AiCore\Domain\Models\AiTask;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\CntTemplate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained(table: (new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('template_id')->constrained(table: (new CntTemplate)->getTable())->restrictOnDelete();
            $table->integer('version')->default(1);
            $table->text('visual_stream');
            $table->text('audio_stream');
            $table->string('status', 15)->default('draft');
            $table->foreignUuid('approved_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: (new AiTask)->getTable())->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['module_id', 'version']);
        });
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CntScript)->getTable();
    }
};
