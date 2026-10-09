<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\ContentModuleStatus;
use ContentStudio\Domain\Content\Models\CntCourse;
use ContentStudio\Domain\Content\Models\CntModule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('course_id')->constrained(table: (new CntCourse)->getTable())->restrictOnDelete();
            $table->smallInteger('sequence');
            $table->string('title', 255);
            $table->text('summary')->nullable();
            $table->smallInteger('target_duration_minutes');
            $table->string('status', 25)->default(ContentModuleStatus::Decomposed->value);
            $table->timestampsTz();
            $table->unique(['course_id', 'sequence']);
        });

        $statuses = $this->enumValues(ContentModuleStatus::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT cnt_modules_status_domain CHECK (status IN ({$statuses}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new CntModule)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
