<?php

declare(strict_types=1);

use AiCore\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table('ai_sessions', function (Blueprint $table): void {
            $table->string('start_fingerprint', 80)->nullable();
            $table->text('voice_continuity')->nullable();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('ai.migrations.execute');
        Schema::table('ai_sessions', fn (Blueprint $table) => $table->dropColumn(['start_fingerprint', 'voice_continuity']));
    }
};
