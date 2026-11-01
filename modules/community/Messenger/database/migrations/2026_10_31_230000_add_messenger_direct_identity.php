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
        Schema::table((new ChannelMeta)->getTable(), function (Blueprint $table): void {
            $table->char('direct_key', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::table((new ChannelMeta)->getTable(), function (Blueprint $table): void {
            $table->dropUnique(['direct_key']);
            $table->dropColumn('direct_key');
        });
    }
};
