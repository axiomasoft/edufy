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
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignUuid('merged_into_id')->nullable()->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('merged_at')->nullable();
        });
        DB::statement(<<<'SQL'
            ALTER TABLE users ADD CONSTRAINT users_merge_pair CHECK (
                (merged_into_id IS NULL AND merged_at IS NULL) OR
                (merged_into_id IS NOT NULL AND merged_at IS NOT NULL AND merged_into_id <> id)
            );
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION idt_guard_merge_shape() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE target_alias uuid;
            BEGIN
                IF TG_OP = 'UPDATE' AND NEW.merged_into_id IS NOT DISTINCT FROM OLD.merged_into_id
                    AND NEW.merged_at IS NOT DISTINCT FROM OLD.merged_at THEN RETURN NEW; END IF;
                IF TG_OP = 'INSERT' AND NEW.merged_into_id IS NULL THEN RETURN NEW; END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('identity-account-merge', 0));
                IF TG_OP = 'UPDATE' AND OLD.merged_into_id IS NOT NULL AND
                    (NEW.merged_into_id IS NULL OR NEW.merged_at IS DISTINCT FROM OLD.merged_at) THEN
                    RAISE EXCEPTION 'Account alias merge evidence is immutable' USING ERRCODE = '23514';
                END IF;
                IF NEW.merged_into_id IS NOT NULL THEN
                    SELECT merged_into_id INTO target_alias FROM users WHERE id = NEW.merged_into_id FOR SHARE;
                    IF NOT FOUND OR target_alias IS NOT NULL OR NEW.merged_into_id = NEW.id
                        OR EXISTS (SELECT 1 FROM users WHERE merged_into_id = NEW.id) THEN
                        RAISE EXCEPTION 'Account alias chain or cycle forbidden' USING ERRCODE = '23514';
                    END IF;
                END IF;
                RETURN NEW;
            END $$;
            CREATE TRIGGER idt_merge_shape BEFORE INSERT OR UPDATE ON users
                FOR EACH ROW EXECUTE FUNCTION idt_guard_merge_shape();

            CREATE OR REPLACE FUNCTION idt_guard_canonical_reference() RETURNS trigger LANGUAGE plpgsql AS $$
            DECLARE col text; ref uuid; alias uuid;
            BEGIN
                FOREACH col IN ARRAY TG_ARGV LOOP
                    IF TG_OP = 'UPDATE' AND (to_jsonb(NEW)->>col) IS NOT DISTINCT FROM (to_jsonb(OLD)->>col) THEN
                        CONTINUE;
                    END IF;
                    ref := (to_jsonb(NEW)->>col)::uuid;
                    IF ref IS NULL THEN CONTINUE; END IF;
                    -- SHARE conflicts with merge's UPDATE lock. After waiting, READ COMMITTED
                    -- observes the committed merge; unrelated historical updates stay legal.
                    SELECT merged_into_id INTO alias FROM users WHERE id = ref FOR SHARE;
                    IF alias IS NOT NULL THEN
                        RAISE EXCEPTION 'New reference to account alias forbidden: %.%', TG_TABLE_NAME, col USING ERRCODE = '23514';
                    END IF;
                END LOOP;
                RETURN NEW;
            END $$;

            DO $$
            DECLARE item record;
            BEGIN
                FOR item IN
                    SELECT c.conrelid::regclass AS tbl, string_agg(quote_literal(a.attname), ', ' ORDER BY a.attname) AS args
                    FROM pg_constraint c
                    JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY(c.conkey)
                    JOIN pg_class t ON t.oid = c.conrelid AND NOT t.relispartition
                    WHERE c.contype = 'f' AND c.confrelid = 'users'::regclass AND c.conrelid <> 'users'::regclass
                    GROUP BY c.conrelid
                LOOP
                    EXECUTE format('CREATE TRIGGER idt_canonical_reference BEFORE INSERT OR UPDATE ON %s FOR EACH ROW EXECUTE FUNCTION idt_guard_canonical_reference(%s)', item.tbl, item.args);
                END LOOP;
            END $$;
            -- Laravel sessions intentionally has no FK, but is an authentication write surface.
            CREATE TRIGGER idt_canonical_reference BEFORE INSERT OR UPDATE ON sessions
                FOR EACH ROW EXECUTE FUNCTION idt_guard_canonical_reference('user_id');
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS idt_guard_canonical_reference() CASCADE;
            DROP FUNCTION IF EXISTS idt_guard_merge_shape() CASCADE;
            ALTER TABLE users DROP CONSTRAINT users_merge_pair;
            SQL);
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['merged_into_id']);
            $table->dropColumn(['merged_into_id', 'merged_at']);
        });
    }
};
