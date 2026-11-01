<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Models\ChannelMeta;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::table((new ChannelMeta)->getTable(), static function (Blueprint $table): void {
            $table->jsonb('agentools_binding')->nullable();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::table((new ChannelMeta)->getTable(), static function (Blueprint $table): void {
            $table->dropColumn('agentools_binding');
        });
    }
};
