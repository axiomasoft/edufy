<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        $concurrently = $this->concurrently();
        DB::statement(<<<SQL
            CREATE INDEX {$concurrently}IF NOT EXISTS carrier_outbox_pending_relay_idx
            ON carrier_outbox (id)
            WHERE relayed_at IS NULL AND status IN ('pending', 'delivering')
            SQL);
    }

    public function down(): void
    {
        $concurrently = $this->concurrently();
        DB::statement("DROP INDEX {$concurrently}IF EXISTS carrier_outbox_pending_relay_idx");
    }

    private function concurrently(): string
    {
        $connection = DB::connection();

        return $connection->transactionLevel() === 0 && ! $connection->getPdo()->inTransaction()
            ? 'CONCURRENTLY '
            : '';
    }
};
