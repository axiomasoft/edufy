<?php

declare(strict_types=1);

namespace Billing\Tests\Support;

use Illuminate\Database\SQLiteConnection;
use PDO;

final class BilliumProjectionFixture
{
    public static function database(): SQLiteConnection
    {
        return self::connections()[0];
    }

    /** @return array{SQLiteConnection, SQLiteConnection} The consumer uses commerce.* and the SQLite facade unqualified names. */
    public static function connections(): array
    {
        $pdo = new PDO('sqlite::memory:');
        $memory = 'file:billing-'.bin2hex(random_bytes(8)).'?mode=memory&cache=shared';
        $pdo->exec('ATTACH DATABASE '.$pdo->quote($memory).' AS commerce');
        $pdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE commerce.bil_projection_cursors (seller_ref TEXT PRIMARY KEY, applied_seq INTEGER DEFAULT 0,
                halted_gap INTEGER DEFAULT 0, updated_at TEXT, complete_through_journal_seq INTEGER DEFAULT 0);
            CREATE TABLE commerce.bil_acquisitions (acquisition_id TEXT, payment_ref TEXT, invoice_ref TEXT,
                seller_ref TEXT, version INTEGER, min_required_seq INTEGER, state TEXT, authority_epoch INTEGER,
                shadow_only INTEGER, acquisition_kind TEXT, replay_payload TEXT, updated_at TEXT);
            CREATE TABLE commerce.bil_payment_reconcile_projections (seller_ref TEXT, operation_ref TEXT,
                invoice_ref TEXT, billing_account_ref TEXT, currency TEXT, observed_state TEXT, execution_state TEXT,
                captured_minor INTEGER DEFAULT 0, refunded_minor INTEGER DEFAULT 0, allocated_minor INTEGER DEFAULT 0,
                evidence_ref TEXT, value_date_utc TEXT, has_open_discrepancy INTEGER DEFAULT 0, source_seq INTEGER,
                updated_at TEXT, PRIMARY KEY(seller_ref, operation_ref, invoice_ref));
            CREATE TABLE commerce.bil_document_projections (seller_ref TEXT, legal_document_ref TEXT,
                billing_account_ref TEXT, economic_ref TEXT, document_type TEXT, status TEXT, currency TEXT,
                total_minor INTEGER, vaulter_file_ref TEXT, pdf_sha256 TEXT, source_seq INTEGER, updated_at TEXT,
                PRIMARY KEY(seller_ref, legal_document_ref));
            CREATE TABLE commerce.bil_document_render_bindings (seller_ref TEXT, legal_document_ref TEXT,
                billing_account_ref TEXT, environment TEXT, document_number TEXT);
            CREATE TABLE carrier_outbox (id TEXT PRIMARY KEY, origin_scope_type TEXT, origin_scope_id TEXT, name TEXT,
                schema_version INTEGER, owner_module TEXT, actor_type TEXT, payload TEXT, occurred_at TEXT,
                created_at TEXT, updated_at TEXT, next_attempt_at TEXT);
            SQL);

        return [
            new SQLiteConnection($pdo),
            new SQLiteConnection(new PDO('sqlite:'.$memory), config: ['driver' => 'sqlite']),
        ];
    }
}
