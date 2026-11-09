<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Additive transport metadata. Old rows remain explicitly unknown; no school/platform backfill is guessed. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carrier_outbox', function (Blueprint $table): void {
            $table->string('origin_scope_type', 40)->nullable();
            $table->string('origin_scope_id', 80)->nullable();
        });
        // Other technical writers retain their opaque typed scope too; the current integration ABI refuses
        // unsupported origins at publication rather than rewriting them as platform or rejecting the owner commit.
        DB::statement('ALTER TABLE carrier_outbox ADD CONSTRAINT carrier_outbox_origin_scope_chk CHECK (origin_scope_type IS NOT NULL OR origin_scope_id IS NULL)');
    }

    public function down(): void
    {
        if (DB::table('carrier_outbox')->whereNull('relayed_at')->whereNotNull('origin_scope_type')->exists()) {
            throw new LogicException('Cannot discard origin scope of unpublished carrier events.');
        }
        DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT carrier_outbox_origin_scope_chk');
        Schema::table('carrier_outbox', function (Blueprint $table): void {
            $table->dropColumn(['origin_scope_type', 'origin_scope_id']);
        });
    }
};
