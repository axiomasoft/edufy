<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * B1.1: the relay marks the owner outbox after the idempotent append to `integration` — appended_at and the catalog
     * version pinned at the first append (contracts.md E1). A lost mark only repeats the append (no second delivery).
     */
    public function up(): void
    {
        Schema::table('domain_event_outbox', function (Blueprint $table): void {
            $table->timestampTz('appended_at')->nullable();
            $table->integer('catalog_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('domain_event_outbox', function (Blueprint $table): void {
            $table->dropColumn(['appended_at', 'catalog_version']);
        });
    }
};
