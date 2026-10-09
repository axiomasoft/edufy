<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::create('domain_event_inbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Нет FK: inbox живёт дольше outbox и сохраняет защиту от дублей.
            $table->uuid('event_id');
            $table->string('consumer_key', 80);
            $table->timestampTz('processed_at')->useCurrent()->index('domain_event_inbox_gc_idx');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(columns: ['event_id', 'consumer_key'], name: 'domain_event_inbox_claim_uniq');
        });
    }

    public function down(): void
    {
        \Platform\Infrastructure\Composition\OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('domain_event_inbox');
    }
};
