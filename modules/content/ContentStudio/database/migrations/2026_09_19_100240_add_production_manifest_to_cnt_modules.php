<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\CntModule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->jsonb('production_manifest')->nullable()->after('age_rated_at');
        });
    }

    public function down(): void
    {
        \ContentStudio\Infrastructure\Composition\OwnerAdmission::require('content.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropColumn('production_manifest');
        });
    }

    private function table(): string
    {
        return (new CntModule)->getTable();
    }
};
