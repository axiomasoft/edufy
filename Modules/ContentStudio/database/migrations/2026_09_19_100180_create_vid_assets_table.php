<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Enums\VidAssetType;
use ContentStudio\Domain\Content\Models\CntModule;
use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Content\Models\VidGenerationJob;
use ContentStudio\Domain\Content\Models\VidScene;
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
            $table->foreignUuid('module_id')->constrained(table: (new CntModule)->getTable())->restrictOnDelete();
            $table->foreignUuid('scene_id')->nullable()->constrained(table: (new VidScene)->getTable())->restrictOnDelete();
            $table->string('asset_type', 20);
            $table->string('storage_ref', 500);
            $table->smallInteger('duration_seconds')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->foreignUuid('generation_job_id')->constrained(table: (new VidGenerationJob)->getTable())->restrictOnDelete();
            $table->timestampsTz();
            $table->index(['module_id', 'asset_type']);
        });

        $assetTypes = $this->enumValues(VidAssetType::cases());
        DB::statement("ALTER TABLE {$this->table()} ADD CONSTRAINT vid_assets_asset_type_domain CHECK (asset_type IN ({$assetTypes}))");
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::dropIfExists($this->table());
    }

    private function table(): string
    {
        return (new VidAsset)->getTable();
    }

    /** @param array<BackedEnum> $cases */
    private function enumValues(array $cases): string
    {
        return implode(',', array_map(fn (BackedEnum $case): string => "'{$case->value}'", $cases));
    }
};
