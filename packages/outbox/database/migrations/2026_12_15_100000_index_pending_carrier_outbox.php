<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE INDEX CONCURRENTLY carrier_outbox_pending_relay_idx
            ON carrier_outbox (id)
            WHERE relayed_at IS NULL AND status IN ('pending', 'delivering')
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP INDEX CONCURRENTLY IF EXISTS carrier_outbox_pending_relay_idx');
    }
};
