<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Platform\Infrastructure\Composition\OwnerAdmission;

return new class extends Migration
{
    public function up(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::create('transcript_cleanup_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('school_id');
            $table->char('token_hash', 64)->unique();
            $table->char('job_hash', 64);
            $table->jsonb('job');
            $table->string('policy', 64);
            $table->timestampTz('created_at');
            $table->timestampTz('expires_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->index(['school_id', 'id']);
        });
        DB::unprepared(<<<'SQL'
ALTER TABLE transcript_cleanup_grants ADD CONSTRAINT transcript_cleanup_grant_shape CHECK (
    token_hash ~ '^[0-9a-f]{64}$' AND job_hash ~ '^[0-9a-f]{64}$'
    AND policy='chatom.technical-retention.v1' AND jsonb_typeof(job)='object'
    AND expires_at>created_at AND expires_at<=created_at+interval '5 minutes'
);
CREATE OR REPLACE FUNCTION transcript_cleanup_grant_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP='DELETE' OR (TG_OP='UPDATE' AND (
        (to_jsonb(NEW)-'revoked_at') IS DISTINCT FROM (to_jsonb(OLD)-'revoked_at')
        OR OLD.revoked_at IS NOT NULL OR NEW.revoked_at IS NULL)) THEN
        RAISE EXCEPTION 'immutable cleanup authority; retain revocation tombstone' USING ERRCODE='23514';
    END IF;
    RETURN NEW;
END $$;
CREATE TRIGGER transcript_cleanup_grant_guard BEFORE UPDATE OR DELETE ON transcript_cleanup_grants
    FOR EACH ROW EXECUTE FUNCTION transcript_cleanup_grant_guard();
SQL);
    }

    public function down(): void
    {
        OwnerAdmission::require('platform.migrations.execute');
        Schema::dropIfExists('transcript_cleanup_grants');
        DB::unprepared('DROP FUNCTION IF EXISTS transcript_cleanup_grant_guard()');
    }
};
