<?php

declare(strict_types=1);

use Billing\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        DB::unprepared(<<<'SQL'
            CREATE TABLE IF NOT EXISTS commerce.bil_projection_cursors (
                seller_ref   TEXT PRIMARY KEY,
                applied_seq  BIGINT NOT NULL DEFAULT 0 CHECK (applied_seq >= 0),
                halted_gap   BOOLEAN NOT NULL DEFAULT false,
                updated_at   TIMESTAMPTZ NOT NULL DEFAULT now()
            );

            CREATE TABLE IF NOT EXISTS commerce.bil_acquisitions (
                acquisition_id       UUID PRIMARY KEY,
                seller_ref           TEXT NOT NULL,
                authority_epoch      BIGINT NOT NULL CHECK (authority_epoch >= 1),
                acquisition_kind     TEXT NOT NULL DEFAULT 'acquiring' CHECK (acquisition_kind IN (
                                         'acquiring', 'b2b_invoice', 'refund'
                                     )),
                shadow_only          BOOLEAN NOT NULL DEFAULT false,
                order_ref            TEXT NOT NULL,
                payment_ref          TEXT NOT NULL,
                state                TEXT NOT NULL CHECK (state IN (
                                         'requested', 'invoiced', 'intent_declared', 'admitted',
                                         'dispatched', 'unknown', 'succeeded', 'failed', 'compensated'
                                     )),
                version              BIGINT NOT NULL DEFAULT 1,
                min_required_seq     BIGINT NOT NULL DEFAULT 0 CHECK (min_required_seq >= 0),
                invoice_ref          TEXT,
                execution_id         TEXT,
                external_payment_ref TEXT,
                confirmation_url     TEXT,
                replay_payload       JSONB NOT NULL DEFAULT '{}'::jsonb,
                created_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
                updated_at           TIMESTAMPTZ NOT NULL DEFAULT now(),
                UNIQUE (seller_ref, payment_ref)
            );

            CREATE TABLE IF NOT EXISTS commerce.bil_document_projections (
                seller_ref          TEXT NOT NULL,
                legal_document_ref  TEXT NOT NULL,
                billing_account_ref TEXT NOT NULL,
                economic_ref        TEXT NOT NULL,
                document_type       TEXT NOT NULL,
                status              TEXT NOT NULL,
                currency            TEXT NOT NULL,
                total_minor         BIGINT NOT NULL,
                vaulter_file_ref    TEXT,
                pdf_sha256          TEXT,
                source_seq          BIGINT NOT NULL CHECK (source_seq >= 1),
                updated_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (seller_ref, legal_document_ref)
            );

            CREATE INDEX IF NOT EXISTS ix_bil_doc_proj_account
                ON commerce.bil_document_projections (seller_ref, billing_account_ref, source_seq DESC);

            CREATE TABLE IF NOT EXISTS commerce.bil_payment_reconcile_projections (
                seller_ref          TEXT NOT NULL,
                operation_ref       TEXT NOT NULL,
                billing_account_ref TEXT NOT NULL,
                invoice_ref         TEXT NOT NULL,
                currency            TEXT NOT NULL,
                captured_minor      BIGINT NOT NULL DEFAULT 0,
                refunded_minor      BIGINT NOT NULL DEFAULT 0,
                allocated_minor     BIGINT NOT NULL DEFAULT 0,
                observed_state      TEXT,
                execution_state     TEXT,
                evidence_ref        TEXT,
                value_date_utc      DATE,
                has_open_discrepancy BOOLEAN NOT NULL DEFAULT false,
                source_seq          BIGINT NOT NULL CHECK (source_seq >= 1),
                updated_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
                PRIMARY KEY (seller_ref, operation_ref, invoice_ref)
            );
            SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('commerce.migrations.execute');

        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS commerce.bil_payment_reconcile_projections;
            DROP TABLE IF EXISTS commerce.bil_document_projections;
            DROP TABLE IF EXISTS commerce.bil_acquisitions;
            DROP TABLE IF EXISTS commerce.bil_projection_cursors;
            SQL);
    }
};
