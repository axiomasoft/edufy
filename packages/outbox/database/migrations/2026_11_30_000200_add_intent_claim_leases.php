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
        Schema::table('carrier_intents', function (Blueprint $table): void {
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('submitting_lease_until')->nullable();
            $table->timestampTz('updated_at')->useCurrent();
            $table->integer('attempt_count')->default(0);
        });

        DB::statement(<<<'SQL'
            ALTER TABLE carrier_intents
                ADD CONSTRAINT carrier_intents_attempt_count_chk CHECK (attempt_count >= 0)
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX carrier_intents_pending_idx
                ON carrier_intents (created_at, id)
                WHERE state = 'pending'
        SQL);

        DB::statement(<<<'SQL'
            CREATE INDEX carrier_intents_submitting_lease_idx
                ON carrier_intents (submitting_lease_until, id)
                WHERE state = 'submitting'
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS carrier_intents_submitting_lease_idx');
        DB::statement('DROP INDEX IF EXISTS carrier_intents_pending_idx');
        DB::statement('ALTER TABLE carrier_intents DROP CONSTRAINT IF EXISTS carrier_intents_attempt_count_chk');

        Schema::table('carrier_intents', function (Blueprint $table): void {
            $table->dropColumn(['claim_token', 'submitting_lease_until', 'updated_at', 'attempt_count']);
        });
    }
};
