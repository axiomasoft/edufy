<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Enums\KbLegalStatus;
use ContentStudio\Domain\Knowledge\Enums\KbSourceType;
use ContentStudio\Domain\Knowledge\Models\KbSource;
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
            $table->string('title', 255);
            $table->string('source_type', 20);
            $table->string('original_author', 255)->nullable();
            $table->smallInteger('original_publication_year')->nullable();
            $table->string('publisher', 255)->nullable();
            $table->string('legal_status', 20)->default(KbLegalStatus::Unreviewed->value);
            $table->text('legal_review_notes')->nullable();
            $table->string('legal_reviewed_by', 255)->nullable();
            $table->timestampTz('legal_reviewed_at')->nullable();
            $table->text('extraction_method')->nullable();
            $table->foreignUuid('created_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_sources_source_type_domain CHECK (source_type IN ({$this->enumValues(KbSourceType::cases())}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_sources_legal_status_domain CHECK (legal_status IN ({$this->enumValues(KbLegalStatus::cases())}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KbSource)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
