<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\CntScript;
use ContentStudio\Domain\Content\Models\VidStoryboard;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('module_id')->constrained(table: (new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('script_id')->constrained(table: (new CntScript)->getTable())->restrictOnDelete();
            $table->foreignUuid('ai_task_id')->nullable();
            $table->string('status', 15)->default('draft');
            $table->foreignUuid('approved_by')->nullable();
            $table->timestampsTz();
            $table->unique(['module_id', 'script_id']);
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new VidStoryboard)->getTable();
    }
};
