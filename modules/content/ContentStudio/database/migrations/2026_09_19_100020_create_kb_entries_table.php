<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Enums\KbEntryMode;
use ContentStudio\Domain\Knowledge\Enums\KbEntryStatus;
use ContentStudio\Domain\Knowledge\Models\KbEntry;
use ContentStudio\Domain\Knowledge\Models\KbSource;
use ContentStudio\Domain\Knowledge\Models\KbTopic;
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
            $table->foreignUuid('topic_id')->constrained(table: (new KbTopic)->getTable())->restrictOnDelete();
            $table->foreignUuid('source_id')->nullable()->constrained(table: (new KbSource)->getTable())->restrictOnDelete();
            $table->nullableUuidMorphs('scope');
            $table->smallInteger('age_min')->nullable();
            $table->smallInteger('age_max')->nullable();
            $table->string('mode', 10);
            $table->integer('version')->default(1);
            $table->jsonb('content');
            $table->string('status', 20)->default(KbEntryStatus::Draft->value);
            $table->foreignUuid('moderated_by')->nullable()->constrained(table: 'users')->restrictOnDelete();
            $table->timestampTz('moderated_at')->nullable();
            $table->foreignUuid('created_by')->constrained(table: 'users')->restrictOnDelete();
            $table->timestampsTz();
        });

        $modes = $this->enumValues(KbEntryMode::cases());
        $statuses = $this->enumValues(KbEntryStatus::cases());

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_entries_mode_domain CHECK (mode IN ({$modes}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_entries_status_domain CHECK (status IN ({$statuses}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_entries_age_domain CHECK (
            (age_min IS NULL OR (age_min >= 0 AND age_min <= 18))
            AND (age_max IS NULL OR (age_max >= 0 AND age_max <= 18))
            AND (age_min IS NULL OR age_max IS NULL OR age_min <= age_max)
        )");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_entries_scope_sync CHECK (
            (scope_type IS NULL AND scope_id IS NULL)
            OR (scope_type IN ('org_schools', 'org_classes') AND scope_id IS NOT NULL)
        )");
        DB::statement("CREATE UNIQUE INDEX kb_entries_published_scope_uniq ON {$this->table()} (topic_id, scope_type, scope_id, age_min, age_max) NULLS NOT DISTINCT WHERE status = 'published'");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new KbEntry)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
