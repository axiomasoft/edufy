<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::table('domain_event_outbox', function (Blueprint $table): void {
            $table->timestampTz('relayed_at')->nullable();
        });
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::table('domain_event_outbox', function (Blueprint $table): void {
            $table->dropColumn('relayed_at');
        });
    }
};
