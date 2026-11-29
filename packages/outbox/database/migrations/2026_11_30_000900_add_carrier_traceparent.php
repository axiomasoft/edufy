<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('carrier_outbox')) {
            return;
        }
        if (! Schema::hasColumn('carrier_outbox', 'traceparent')) {
            Schema::table('carrier_outbox', function (Blueprint $table): void {
                $table->string('traceparent', 55)->nullable();
            });
        }
        DB::statement(<<<'SQL'
            DO $do$ BEGIN
                ALTER TABLE carrier_outbox
                    ADD CONSTRAINT carrier_outbox_traceparent_chk
                    CHECK (
                        traceparent IS NULL
                        OR (
                            traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$'
                            AND substr(traceparent, 4, 32) <> '00000000000000000000000000000000'
                            AND substr(traceparent, 37, 16) <> '0000000000000000'
                        )
                    );
            EXCEPTION WHEN duplicate_object THEN NULL;
            END $do$;
        SQL);
    }

    public function down(): void
    {
        if (! Schema::hasTable('carrier_outbox')) {
            return;
        }
        DB::statement('ALTER TABLE carrier_outbox DROP CONSTRAINT IF EXISTS carrier_outbox_traceparent_chk');
        if (Schema::hasColumn('carrier_outbox', 'traceparent')) {
            Schema::table('carrier_outbox', function (Blueprint $table): void {
                $table->dropColumn('traceparent');
            });
        }
    }
};
