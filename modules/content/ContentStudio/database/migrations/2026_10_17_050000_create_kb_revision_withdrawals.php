<?php

declare(strict_types=1);

use ContentStudio\Domain\Knowledge\Models\KbPublicationBasis;
use ContentStudio\Domain\Knowledge\Models\KbRevisionWithdrawal;
use ContentStudio\Infrastructure\Composition\OwnerAdmission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        Schema::create((new KbRevisionWithdrawal)->getTable(), function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('basis_id')->unique()->constrained((new KbPublicationBasis)->getTable())->restrictOnDelete();
            $table->uuid('event_id');
            $table->uuid('school_id')->nullable()->index();
            $table->string('effect', 40);
            $table->timestampTz('created_at');
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION kb_withdrawal_custody() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP <> 'INSERT' THEN
        RAISE EXCEPTION 'KB withdrawal authority cannot be removed or rewritten' USING ERRCODE = '23514';
    END IF;
    -- Same lock/order as publication. An in-flight allow cannot pass an already committed withdrawal.
    PERFORM e.id FROM kb_entries e JOIN kb_publication_bases b ON b.entry_id = e.id
        WHERE b.id = NEW.basis_id FOR UPDATE OF e;
    IF NOT EXISTS (SELECT 1 FROM kb_publication_bases b WHERE b.id = NEW.basis_id
        AND b.owner = 'content' AND b.verdict_id IS NOT NULL AND b.accepted_at IS NOT NULL
        AND b.school_id IS NOT DISTINCT FROM NEW.school_id) THEN
        RAISE EXCEPTION 'KB withdrawal requires exact accepted custody' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER kb_withdrawal_custody BEFORE INSERT OR UPDATE OR DELETE ON kb_revision_withdrawals
    FOR EACH ROW EXECUTE FUNCTION kb_withdrawal_custody();
CREATE OR REPLACE FUNCTION kb_withdrawn_publication_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.status = 'published' AND EXISTS (SELECT 1 FROM kb_revision_withdrawals w WHERE w.basis_id = NEW.published_basis_id) THEN
        RAISE EXCEPTION 'Withdrawn KB revision cannot be published again' USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER kb_withdrawn_publication_guard BEFORE INSERT OR UPDATE ON kb_entries
    FOR EACH ROW EXECUTE FUNCTION kb_withdrawn_publication_guard();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('content.migrations.execute');
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE '.(new KbRevisionWithdrawal)->getTable().' ADD CONSTRAINT kb_withdrawal_rollback_safe CHECK (false)');
            DB::unprepared('DROP TRIGGER kb_withdrawn_publication_guard ON kb_entries; DROP FUNCTION kb_withdrawn_publication_guard(); DROP FUNCTION kb_withdrawal_custody() CASCADE;');
            Schema::drop((new KbRevisionWithdrawal)->getTable());
        });
    }
};
