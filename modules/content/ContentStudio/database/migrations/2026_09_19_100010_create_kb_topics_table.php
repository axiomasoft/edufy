<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbTopic;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\Discipline;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('topic_key', 120)->unique();
            $table->string('title', 255);
            $table->foreignUuid('discipline_id')->nullable()->constrained(table: (new Discipline)->getTable())->nullOnDelete();
            $table->text('description')->nullable();
            $table->smallInteger('default_age_min')->nullable();
            $table->smallInteger('default_age_max')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_topics_default_age_domain CHECK (
            (default_age_min IS NULL OR (default_age_min >= 0 AND default_age_min <= 18))
            AND (default_age_max IS NULL OR (default_age_max >= 0 AND default_age_max <= 18))
            AND (default_age_min IS NULL OR default_age_max IS NULL OR default_age_min <= default_age_max)
        )");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KbTopic)->getTable();
    }
};
