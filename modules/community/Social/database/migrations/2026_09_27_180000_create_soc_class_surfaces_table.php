<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;
use SchoolOrg\Domain\Models\SchoolClass;
use Social\Domain\Models\ClassSurface;

return new class extends Migration
{
    public function up(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('school_id')->constrained(table: (new School)->getTable())->restrictOnDelete();
            $table->foreignUuid('class_id')->unique()->constrained(table: (new SchoolClass)->getTable())->restrictOnDelete();
            $table->timestampTz('archived_at')->nullable();
            $table->foreignUuid('archived_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['school_id', 'archived_at']);
        });
    }

    public function down(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new ClassSurface)->getTable();
    }
};
