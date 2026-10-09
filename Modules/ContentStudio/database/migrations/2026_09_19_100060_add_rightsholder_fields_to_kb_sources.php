<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Enums\KbEditionKind;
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
        DB::statement("ALTER TABLE {$this->table()} ALTER COLUMN source_type TYPE varchar(30)");

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('edition_kind', 20)->default(KbEditionKind::Original->value);
            $table->foreignUuid('original_edition_source_id')->nullable()->constrained(table: $this->table())->nullOnDelete();
            $table->jsonb('authors')->default('[]');
            $table->boolean('legal_entity_rightsholder_before_1993')->default(false);
            $table->smallInteger('first_lawful_publication_year')->nullable();
            $table->text('public_domain_basis')->nullable();
            $table->text('license_basis')->nullable();
        });

        DB::statement("ALTER TABLE {$this->table()} ALTER COLUMN extraction_method TYPE jsonb USING CASE WHEN extraction_method IS NULL THEN NULL ELSE jsonb_build_object('legacy_text', extraction_method) END");

        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT kb_sources_edition_kind_domain CHECK (edition_kind IN ({$this->enumValues(KbEditionKind::cases())}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT IF EXISTS kb_sources_edition_kind_domain");

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropConstrainedForeignId('original_edition_source_id');
            $table->dropColumn([
                'edition_kind',
                'authors',
                'legal_entity_rightsholder_before_1993',
                'first_lawful_publication_year',
                'public_domain_basis',
                'license_basis',
            ]);
        });

        DB::statement("ALTER TABLE {$this->table()} ALTER COLUMN extraction_method TYPE text USING extraction_method->>'legacy_text'");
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
