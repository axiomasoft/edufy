<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\VidScene;
use ContentStudio\Domain\Content\Models\VidStoryboard;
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
            $table->foreignUuid('storyboard_id')->constrained(table: (new VidStoryboard)->getTable())->restrictOnDelete();
            $table->smallInteger('sequence');
            $table->text('description');
            $table->smallInteger('duration_seconds')->nullable();
            $table->foreignUuid('reference_image_ref')->nullable()->constrained(table: 'att_files')->restrictOnDelete();
            $table->timestampsTz();
            $table->unique(['storyboard_id', 'sequence']);
        });
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new VidScene)->getTable();
    }
};
