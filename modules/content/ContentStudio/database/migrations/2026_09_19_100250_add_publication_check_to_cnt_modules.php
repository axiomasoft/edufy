<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::statement('ALTER TABLE '.$this->table()." ADD CONSTRAINT cnt_modules_published_publication_check CHECK (
            status <> 'published' OR (
                age_rating IS NOT NULL
                AND age_rating_basis IS NOT NULL
                AND production_manifest IS NOT NULL
            )
        )");
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::statement('ALTER TABLE '.$this->table().' DROP CONSTRAINT IF EXISTS cnt_modules_published_publication_check');
    }

    private function table(): string
    {
        return (new CntModule)->getTable();
    }
};
