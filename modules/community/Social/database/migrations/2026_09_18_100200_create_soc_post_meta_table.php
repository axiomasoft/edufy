<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SchoolOrg\Domain\Models\School;
use Social\Domain\Enums\PostMetaKind;
use Social\Domain\Models\PostMeta;

return new class extends Migration
{
    public function up(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::create($this->table(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('sockit_post_ref', 40)->unique();
            $table->foreignUuid('school_id')->nullable()->constrained(table: (new School)->getTable())->nullOnDelete();
            $table->string('kind', 15)->default(PostMetaKind::Post->value);
            $table->foreignUuid('about_student_id')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->jsonb('depicted_student_ids')->nullable();
            $table->string('source_post_ref', 40)->nullable();
            $table->foreignUuid('ai_task_id')->nullable()->constrained(table: 'ai_tasks')->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['about_student_id', 'id']);
            $table->index(['school_id', 'kind', 'id']);
        });

        $kinds = $this->enumValues(PostMetaKind::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT soc_post_meta_kind_domain CHECK (kind IN ({$kinds}))");
    }

    public function down(): void
    {
        \Social\Infrastructure\Composition\OwnerAdmission::require('community.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new PostMeta)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
