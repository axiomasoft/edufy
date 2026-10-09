<?php

declare(strict_types=1);

use ContentStudio\Domain\Content\Models\VidAsset;
use ContentStudio\Domain\Knowledge\Models\KbPretrainingCompletion;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->foreign('video_ref')
                ->references('id')
                ->on((new VidAsset)->getTable())
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::table($this->table(), function (Blueprint $table): void {
            $table->dropForeign(['video_ref']);
        });
    }

    private function table(): string
    {
        return (new KbPretrainingCompletion)->getTable();
    }
};
