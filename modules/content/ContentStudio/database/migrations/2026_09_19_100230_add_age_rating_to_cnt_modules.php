<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\AgeRating;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->string('age_rating', 4)->nullable()->after('status');
            $table->text('age_rating_basis')->nullable()->after('age_rating');
            $table->foreignUuid('age_rated_by')->nullable()->after('age_rating_basis');
            $table->timestampTz('age_rated_at')->nullable()->after('age_rated_by');
        });

        $ratings = $this->enumValues(AgeRating::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT cnt_modules_age_rating_domain CHECK (age_rating IS NULL OR age_rating IN ({$ratings}))");
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT cnt_modules_age_rating_basis_nonempty CHECK (age_rating_basis IS NULL OR length(trim(age_rating_basis)) > 0)");
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT IF EXISTS cnt_modules_age_rating_basis_nonempty");
        DB::statement("ALTER TABLE {$this->table()} DROP CONSTRAINT IF EXISTS cnt_modules_age_rating_domain");

        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('age_rated_by'); // up() adds a plain column without a foreign key
            $table->dropColumn(['age_rating', 'age_rating_basis', 'age_rated_at']);
        });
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
