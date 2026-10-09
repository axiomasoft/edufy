<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntStyleProfile;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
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
            $table->foreignUuid('kb_entry_id')->constrained(table: (new KbEntry)->getTable())->restrictOnDelete();
            $table->foreignUuid('discipline_id')->nullable()->constrained(table: 'edu_disciplines')->restrictOnDelete();
            $table->string('title', 255);
            $table->foreignUuid('style_profile_id')->constrained(table: (new CntStyleProfile)->getTable())->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CntCourse)->getTable();
    }
};
