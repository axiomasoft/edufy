<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntStyleProfile;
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
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->foreignUuid('character_sheet_ref')->nullable()->constrained(table: 'att_files')->restrictOnDelete();
            $table->jsonb('palette')->nullable();
            $table->string('voice_profile_ref', 255)->nullable();
            $table->string('tone', 100)->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->foreignUuid('created_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CntStyleProfile)->getTable();
    }
};
