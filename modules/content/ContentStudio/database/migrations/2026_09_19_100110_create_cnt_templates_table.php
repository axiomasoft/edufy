<?php

declare(strict_types=1);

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
            $table->string('template_key', 60)->unique();
            $table->string('title', 255);
            $table->jsonb('structure');
            $table->jsonb('style_tags')->nullable();
            $table->smallInteger('target_age_min')->nullable();
            $table->smallInteger('target_age_max')->nullable();
            $table->boolean('is_active')->default(true);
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
        return (new CntTemplate)->getTable();
    }
};
