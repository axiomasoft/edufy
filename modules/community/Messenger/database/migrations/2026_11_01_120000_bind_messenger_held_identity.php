<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Messenger\Domain\Models\HeldMessage;
use Messenger\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        Schema::table((new HeldMessage)->getTable(), function (Blueprint $table): void {
            $table->uuid('school_id')->nullable()->index();
            $table->char('source_key', 64)->nullable()->unique();
            $table->char('source_hash', 64)->nullable();
            $table->char('prescreen_request_id', 64)->nullable();
            $table->uuid('prescreen_id')->nullable();
            $table->uuid('released_by')->nullable();
        });
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION msg_held_binding_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF OLD.source_key IS NOT NULL AND
       (to_jsonb(OLD) - ARRAY['status','released_message_ref','released_by','updated_at']) IS DISTINCT FROM
       (to_jsonb(NEW) - ARRAY['status','released_message_ref','released_by','updated_at']) THEN
        RAISE EXCEPTION 'MESSENGER_HELD_BINDING_IMMUTABLE';
    END IF;
    IF OLD.status = 'released' AND ROW(OLD.status,OLD.released_message_ref,OLD.released_by)
       IS DISTINCT FROM ROW(NEW.status,NEW.released_message_ref,NEW.released_by) THEN
        RAISE EXCEPTION 'MESSENGER_HELD_RELEASE_IMMUTABLE';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER msg_held_binding_guard BEFORE UPDATE ON msg_held_messages
    FOR EACH ROW EXECUTE FUNCTION msg_held_binding_guard();
ALTER TABLE msg_held_messages ADD CONSTRAINT msg_held_binding_complete CHECK
    (source_key IS NULL OR (source_hash IS NOT NULL AND prescreen_request_id IS NOT NULL
     AND prescreen_id IS NOT NULL AND client_message_id IS NOT NULL));
ALTER TABLE msg_held_messages ADD CONSTRAINT msg_held_release_complete CHECK
    (source_key IS NULL OR status <> 'released' OR (released_message_ref IS NOT NULL AND released_by IS NOT NULL));
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('community.migrations.execute');
        DB::unprepared('DROP TRIGGER msg_held_binding_guard ON msg_held_messages; DROP FUNCTION msg_held_binding_guard();
            ALTER TABLE msg_held_messages DROP CONSTRAINT msg_held_binding_complete, DROP CONSTRAINT msg_held_release_complete;');
        Schema::table((new HeldMessage)->getTable(), function (Blueprint $table): void {
            $table->dropUnique(['source_key']);
            $table->dropIndex(['school_id']);
            $table->dropColumn(['school_id', 'source_key', 'source_hash', 'prescreen_request_id', 'prescreen_id', 'released_by']);
        });
    }
};
