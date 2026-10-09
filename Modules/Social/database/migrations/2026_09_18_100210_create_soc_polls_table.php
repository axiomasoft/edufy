<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Social\Domain\Models\Poll;

return new class extends Migration
{
    public function up(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('sockit_post_ref', 40)->unique();
            $table->string('question');
            $table->jsonb('options');
            $table->boolean('multiple')->default(false);
            $table->timestampTz('closes_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new Poll)->getTable();
    }
};
