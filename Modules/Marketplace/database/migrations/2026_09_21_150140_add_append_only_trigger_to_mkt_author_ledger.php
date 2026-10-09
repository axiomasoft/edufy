<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Marketplace\Domain\Market\Models\MktAuthorLedgerEntry;

return new class extends Migration
{
    public function up(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        $table = (new MktAuthorLedgerEntry)->getTable();
        if ($table !== 'mkt_author_ledger') {
            throw new RuntimeException('mkt author ledger table name drifted from mkt_author_ledger.');
        }

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION mkt_author_ledger_append_only()
            RETURNS trigger
            LANGUAGE plpgsql
            AS $$
            BEGIN
                RAISE EXCEPTION 'mkt_author_ledger is append-only';
            END;
            $$;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER mkt_author_ledger_append_only_trigger
            BEFORE UPDATE OR DELETE ON mkt_author_ledger
            FOR EACH ROW
            EXECUTE FUNCTION mkt_author_ledger_append_only();
            SQL);
    }

    public function down(): void
    {
        \Marketplace\Infrastructure\Composition\OwnerAdmission::require('commerce.migrations.execute');
        $table = (new MktAuthorLedgerEntry)->getTable();
        if ($table !== 'mkt_author_ledger') {
            throw new RuntimeException('mkt author ledger table name drifted from mkt_author_ledger.');
        }

        DB::unprepared('DROP TRIGGER IF EXISTS mkt_author_ledger_append_only_trigger ON mkt_author_ledger');
        DB::unprepared('DROP FUNCTION IF EXISTS mkt_author_ledger_append_only()');
    }
};
